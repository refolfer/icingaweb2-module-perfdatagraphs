<?php

namespace Icinga\Module\Perfdatagraphs\Controllers;

use Icinga\Module\Perfdatagraphs\Common\PerfdataChart;
use Icinga\Module\Perfdatagraphs\Icingadb\IcingaObjectHelper as IcingadbObjectHelper;
use Icinga\Module\Monitoring\Backend\MonitoringBackend;
use Icinga\Module\Icingadb\Model\Host as IcingadbHost;
use Icinga\Module\Icingadb\Model\Service as IcingadbService;
use Icinga\Web\Widget\FilterEditor;
use ipl\Html\Html;
use ipl\Html\HtmlString;
use ipl\Web\Compat\CompatController;
use ipl\Stdlib\Filter;

/** Browse performance graphs for monitored hosts and services. */
class PerfdatagraphsController extends CompatController
{
    use PerfdataChart;

    protected bool $disableDefaultAutoRefresh = true;

    public function indexAction(): void
    {
        $kind = $this->params->get('type', 'all');
        if (! in_array($kind, ['all', 'host', 'service'], true)) {
            $kind = 'all';
        }
        $this->tabs->add('Hosts', ['url' => 'perfdatagraphs/perfdatagraphs?type=host']);
        $this->tabs->add('Services', ['url' => 'perfdatagraphs/perfdatagraphs?type=service']);
        $this->tabs->activate($kind === 'host' ? 'Hosts' : ($kind === 'service' ? 'Services' : 'Hosts'));
        $content = Html::tag('div', ['class' => 'perfdatagraphs-overview'], [
            Html::tag('h1', $this->translate($kind === 'service' ? 'Services' : 'Hosts'))
        ]);

        $backendType = $this->getMonitoringBackendType();
        if ($backendType === 'icingadb') {
            $this->addIcingadbObjects($content, $kind);
        } elseif ($backendType === 'ido') {
            $this->addIdoObjects($content, $kind);
        } else {
            $content->add(Html::tag('p', ['class' => 'message-info'], $this->translate('No monitoring backend is available.')));
        }

        $this->addContent(new HtmlString($content->render()));
    }

    private function getMonitoringBackendType(): ?string
    {
        if (class_exists(IcingadbHost::class)) {
            try {
                IcingadbHost::on((new IcingadbObjectHelper())->getDb())->limit(1)->first();
                return 'icingadb';
            } catch (\Throwable $e) {
                // Icinga DB may be installed but not configured; try IDO below.
            }
        }

        try {
            MonitoringBackend::instance();
            return 'ido';
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function addIcingadbObjects($content, string $kind): void
    {
        $helper = new IcingadbObjectHelper();
        if ($kind !== 'service') {
            $hosts = IcingadbHost::on($helper->getDb())->with(['state'])->orderBy('name');
            $helper->applyRestrictions($hosts);
            $this->addClassicFilter($content, $hosts, ['name' => $this->translate('Hostname')], ['name']);
            $hostRows = [];
            foreach ($hosts as $host) {
                $hostRows[] = $host;
            }
            $this->renderHostSection($content, $hostRows, false);
        }

        if ($kind !== 'host') {
            $services = IcingadbService::on($helper->getDb())->with(['state', 'host'])->orderBy('host.name')->orderBy('name');
            $helper->applyRestrictions($services);
            $this->addClassicFilter(
                $content,
                $services,
                [
                    'host.name' => $this->translate('Hostname'),
                    'name' => $this->translate('Service')
                ],
                ['host.name', 'name']
            );
            $serviceRows = [];
            foreach ($services as $service) {
                $serviceRows[] = $service;
            }
            $this->renderServiceSection($content, $serviceRows, false);
        }
    }

    private function addIdoObjects($content, string $kind): void
    {
        $backend = MonitoringBackend::instance();
        if ($kind !== 'service') {
            $hosts = $backend->select()->from('hoststatus', ['host_name', 'host_check_command']);
            $this->addClassicFilter($content, $hosts, ['host_name' => $this->translate('Hostname')], ['host_name']);
            $this->applyRestriction('monitoring/filter/objects', $hosts);
            $this->renderHostSection($content, $hosts->getQuery()->fetchAll(), true);
        }

        if ($kind !== 'host') {
            $services = $backend->select()->from('servicestatus', [
                'host_name',
                'service_description',
                'service_check_command'
            ]);
            $this->addClassicFilter(
                $content,
                $services,
                [
                    'host_name' => $this->translate('Hostname'),
                    'service_description' => $this->translate('Service')
                ],
                ['host_name', 'service_description']
            );
            $this->applyRestriction('monitoring/filter/objects', $services);
            $this->renderServiceSection($content, $services->getQuery()->fetchAll(), true);
        }
    }

    private function addClassicFilter($content, $query, array $columns, array $searchColumns): void
    {
        $filterEditor = (new FilterEditor(['query' => $query]))
            ->setColumns($columns)
            ->setSearchColumns($searchColumns)
            ->preserveParams('type');
        $filterEditor->handleRequest($this->getRequest());
        $content->add(new HtmlString($filterEditor->render()));
    }

    private function renderHostSection($content, array $hosts, bool $isIdo): void
    {
        $section = Html::tag('section', ['class' => 'perfdatagraphs-object-section']);
        $section->add(Html::tag('h2', $this->translate('Hosts')));
        foreach ($hosts as $host) {
            $name = $isIdo ? $host->host_name : $host->name;
            $command = $isIdo ? ($host->host_check_command ?? '') : ($host->checkcommand_name ?? '');
            $section->add(Html::tag('article', ['class' => 'perfdatagraphs-object'], [
                Html::tag('h3', Html::tag('a', ['href' => 'monitoring/host/show?host=' . rawurlencode($name)], $name)),
                $this->createChart($name, $command, $command, true)
            ]));
        }
        if (count($hosts) === 0) {
            $section->add(Html::tag('p', $this->translate('No hosts found.')));
        }
        $content->add($section);
    }

    private function renderServiceSection($content, array $services, bool $isIdo): void
    {
        $section = Html::tag('section', ['class' => 'perfdatagraphs-object-section']);
        $section->add(Html::tag('h2', $this->translate('Services')));
        foreach ($services as $service) {
            $host = $isIdo ? $service->host_name : $service->host->name;
            $name = $isIdo ? $service->service_description : $service->name;
            $command = $isIdo ? ($service->service_check_command ?? '') : ($service->checkcommand_name ?? '');
            $section->add(Html::tag('article', ['class' => 'perfdatagraphs-object'], [
                Html::tag('h3', [
                    Html::tag('a', ['href' => 'monitoring/host/show?host=' . rawurlencode($host)], $host),
                    ' / ',
                    Html::tag('a', ['href' => 'monitoring/service/show?host=' . rawurlencode($host) . '&service=' . rawurlencode($name)], $name)
                ]),
                $this->createChart($host, $name, $command, false)
            ]));
        }
        if (count($services) === 0) {
            $section->add(Html::tag('p', $this->translate('No services found.')));
        }
        $content->add($section);
    }
}
