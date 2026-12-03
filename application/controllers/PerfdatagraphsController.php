<?php

namespace Icinga\Module\Perfdatagraphs\Controllers;

use Icinga\Module\Perfdatagraphs\Common\PerfdataChart;
use Icinga\Module\Perfdatagraphs\Icingadb\IcingaObjectHelper as IcingadbObjectHelper;
use Icinga\Module\Monitoring\Backend\MonitoringBackend;
use Icinga\Module\Monitoring\Object\Host as IdoHost;
use Icinga\Module\Monitoring\Object\Service as IdoService;
use Icinga\Module\Icingadb\Model\Host as IcingadbHost;
use Icinga\Module\Icingadb\Model\Service as IcingadbService;
use Icinga\Data\Filter\Filter as IdoFilter;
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
        $this->tabs->add('Overview', ['url' => 'perfdatagraphs'])->activate('Overview');

        $kind = $this->params->get('type', 'all');
        if (! in_array($kind, ['all', 'host', 'service'], true)) {
            $kind = 'all';
        }
        $hostFilter = trim((string) $this->params->get('host', ''));

        $form = Html::tag('form', [
            'method' => 'get',
            'action' => $this->getRequest()->getUrl()->getPath(),
            'class' => 'perfdatagraphs-overview-filter'
        ], [
            Html::tag('label', ['for' => 'perfdatagraphs-type'], $this->translate('Object type')),
            Html::tag('select', ['id' => 'perfdatagraphs-type', 'name' => 'type'], [
                Html::tag('option', ['value' => 'all', 'selected' => $kind === 'all' ? 'selected' : null], $this->translate('All')),
                Html::tag('option', ['value' => 'host', 'selected' => $kind === 'host' ? 'selected' : null], $this->translate('Hosts')),
                Html::tag('option', ['value' => 'service', 'selected' => $kind === 'service' ? 'selected' : null], $this->translate('Services'))
            ]),
            Html::tag('label', ['for' => 'perfdatagraphs-host'], $this->translate('Host')),
            Html::tag('input', ['id' => 'perfdatagraphs-host', 'name' => 'host', 'type' => 'search', 'value' => $hostFilter]),
            Html::tag('button', ['type' => 'submit', 'class' => 'button'], $this->translate('Filter')),
            Html::tag('a', ['href' => 'perfdatagraphs', 'class' => 'button'], $this->translate('Reset'))
        ]);

        $content = Html::tag('div', ['class' => 'perfdatagraphs-overview'], [
            Html::tag('h1', $this->translate('Performance Graphs')),
            $form
        ]);

        $backendType = $this->getMonitoringBackendType();
        if ($backendType === 'icingadb') {
            $this->addIcingadbObjects($content, $kind, $hostFilter);
        } elseif ($backendType === 'ido') {
            $this->addIdoObjects($content, $kind, $hostFilter);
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

    private function addIcingadbObjects($content, string $kind, string $hostFilter): void
    {
        $helper = new IcingadbObjectHelper();
        if ($kind !== 'service') {
            $hosts = IcingadbHost::on($helper->getDb())->with(['state'])->orderBy('name');
            if ($hostFilter !== '') {
                $hosts->filter(Filter::like('name', '%' . $hostFilter . '%'));
            }
            $helper->applyRestrictions($hosts);
            $hostRows = [];
            foreach ($hosts as $host) {
                $hostRows[] = $host;
            }
            $this->renderHostSection($content, $hostRows, false);
        }

        if ($kind !== 'host') {
            $services = IcingadbService::on($helper->getDb())->with(['state', 'host'])->orderBy('host.name')->orderBy('name');
            if ($hostFilter !== '') {
                $services->filter(Filter::like('host.name', '%' . $hostFilter . '%'));
            }
            $helper->applyRestrictions($services);
            $serviceRows = [];
            foreach ($services as $service) {
                $serviceRows[] = $service;
            }
            $this->renderServiceSection($content, $serviceRows, false);
        }
    }

    private function addIdoObjects($content, string $kind, string $hostFilter): void
    {
        $backend = MonitoringBackend::instance();
        if ($kind !== 'service') {
            $hosts = new IdoHost($backend);
            $hosts->setColumns(['host_name', 'host_check_command']);
            if ($hostFilter !== '') {
                $hosts->applyFilter(IdoFilter::like('host_name', '*' . $hostFilter . '*'));
            }
            $this->renderHostSection($content, $hosts->fetch(), true);
        }

        if ($kind !== 'host') {
            $services = new IdoService($backend);
            $services->setColumns(['host_name', 'service_description', 'check_command']);
            if ($hostFilter !== '') {
                $services->applyFilter(IdoFilter::like('host_name', '*' . $hostFilter . '*'));
            }
            $this->renderServiceSection($content, $services->fetch(), true);
        }
    }

    private function renderHostSection($content, array $hosts, bool $isIdo): void
    {
        $section = Html::tag('section', ['class' => 'perfdatagraphs-object-section']);
        $section->add(Html::tag('h2', $this->translate('Hosts')));
        foreach ($hosts as $host) {
            $name = $isIdo ? $host->getName() : $host->name;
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
            $host = $isIdo ? $service->getHost()->getName() : $service->host->name;
            $name = $isIdo ? $service->getName() : $service->name;
            $command = $isIdo ? ($service->check_command ?? '') : ($service->checkcommand_name ?? '');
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
