<?php

namespace Icinga\Module\Perfdatagraphs\Controllers;

use GuzzleHttp\Psr7\ServerRequest;
use Icinga\Module\Perfdatagraphs\Common\PerfdataChart;
use Icinga\Module\Perfdatagraphs\Icingadb\IcingaObjectHelper as IcingadbObjectHelper;
use Icinga\Module\Monitoring\Backend\MonitoringBackend;
use Icinga\Module\Icingadb\Model\Host as IcingadbHost;
use Icinga\Module\Icingadb\Model\Service as IcingadbService;
use Icinga\Module\Icingadb\Common\SearchControls;
use Icinga\Module\Icingadb\Web\Control\SearchBar\ObjectSuggestions;
use Icinga\Module\Perfdatagraphs\Widget\QuickActions;
use Icinga\Web\Url as IcingaUrl;
use Icinga\Web\Widget\FilterEditor;
use ipl\Html\Html;
use ipl\Html\HtmlString;
use ipl\Web\Compat\CompatController;
use ipl\Web\Url;
use ipl\Stdlib\Filter;

/** Browse performance graphs for monitored hosts and services. */
class PerfdatagraphsController extends CompatController
{
    use PerfdataChart;
    use SearchControls;

    protected bool $disableDefaultAutoRefresh = true;

    private const SEARCH_PRESERVED_PARAMS = [
        'perfdatagraphs.duration',
        'perfdatagraphs.mode',
        'perfdatagraphs.from',
        'perfdatagraphs.to',
        'perfdatagraphs.grouped'
    ];

    public function indexAction(): void
    {
        $kind = $this->params->shift('type', 'all');
        // The PDF exporter adds this transport parameter to the request. It
        // controls response rendering and must not be parsed as a filter term.
        $this->params->shift('format');
        foreach (self::SEARCH_PRESERVED_PARAMS as $param) {
            $this->params->shift($param);
        }
        if (! in_array($kind, ['all', 'host', 'service'], true)) {
            $kind = 'all';
        }
        if ($kind === 'all') {
            $this->renderLandingPage();
            return;
        }

        $this->tabs->add('PerfGraphs', ['url' => 'perfdatagraphs/perfdatagraphs']);
        $this->tabs->activate('PerfGraphs');
        $backendType = $this->getMonitoringBackendType();
        if ($backendType === 'icingadb') {
            $this->renderIcingadbObjects($kind);
            return;
        }

        $content = Html::tag('div', ['class' => 'perfdatagraphs-overview'], [
            Html::tag('h1', $this->translate($kind === 'service' ? 'Services' : 'Hosts'))
        ]);

        if ($backendType === 'ido') {
            $this->addIdoObjects($content, $kind);
        } else {
            $content->add(Html::tag('p', ['class' => 'message-info'], $this->translate('No monitoring backend is available.')));
        }

        $this->addContent(new HtmlString($content->render()));
    }

    private function renderLandingPage(): void
    {
        $items = Html::tag('div', ['class' => 'perfdatagraphs-landing'], [
            $this->createLandingLink('Hosts', 'Open hosts', IcingaUrl::fromPath(
                'perfdatagraphs/perfdatagraphs',
                ['type' => 'host']
            )->getAbsoluteUrl()),
            $this->createLandingLink('Services', 'Open services', IcingaUrl::fromPath(
                'perfdatagraphs/perfdatagraphs',
                ['type' => 'service']
            )->getAbsoluteUrl())
        ]);

        $this->tabs->add('PerfGraphs', ['url' => 'perfdatagraphs/perfdatagraphs']);
        $this->tabs->activate('PerfGraphs');
        $this->addContent($items);
    }

    private function createLandingLink(string $label, string $description, string $url)
    {
        return Html::tag('a', ['class' => 'perfdatagraphs-landing-item', 'href' => $url], [
            Html::tag('i', ['class' => 'icon-forward', 'aria-hidden' => 'true']),
            Html::tag('span', ['class' => 'perfdatagraphs-landing-label'], [
                Html::tag('strong', $this->translate($label)),
                Html::tag('small', $this->translate($description))
            ])
        ]);
    }

    public function completeAction(): void
    {
        $suggestions = new ObjectSuggestions();
        $suggestions->setModel(
            $this->params->get('type') === 'service' ? IcingadbService::class : IcingadbHost::class
        );
        $suggestions->forRequest(ServerRequest::fromGlobals());
        $this->getDocument()->add($suggestions);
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

    private function renderIcingadbObjects(string $kind): void
    {
        $helper = new IcingadbObjectHelper();
        if ($kind === 'service') {
            $query = IcingadbService::on($helper->getDb())->with(['state', 'host']);
            $query->filter(Filter::like('state.performance_data', '*'));
            $helper->applyRestrictions($query);
            $sortControl = $this->createSortControl($query, [
                'service.display_name' => $this->translate('Servicename'),
                'host.display_name' => $this->translate('Hostname')
            ]);
        } else {
            $query = IcingadbHost::on($helper->getDb())->with('state');
            $query->filter(Filter::like('state.performance_data', '*'));
            $helper->applyRestrictions($query);
            $sortControl = $this->createSortControl($query, [
                'host.display_name' => $this->translate('Hostname')
            ]);
        }

        $limitControl = $this->createLimitControl();
        $paginationControl = $this->createPaginationControl($query);
        $searchBar = $this->createSearchBar($query, [
            $limitControl->getLimitParam(),
            $sortControl->getSortParam(),
            'type',
            ...self::SEARCH_PRESERVED_PARAMS
        ]);
        // The SearchControls compatibility layer updates the filter and
        // redirect URL on submit. Redirect explicitly because newer IPL Forms
        // emit ON_SUBMIT instead of the deprecated ON_SUCCESS event.
        if ($searchBar->hasBeenSent()) {
            $this->getResponse()->redirectAndExit($searchBar->getRedirectUrl());
        }

        $query->filter($searchBar->getFilter());

        $this->addControl($paginationControl);
        $this->addControl($limitControl);
        $this->addControl($sortControl);
        $this->addControl($searchBar);
        $this->addControl(new QuickActions(Url::fromRequest(), true, true));
        $this->setAutorefreshInterval(30);

        $grid = Html::tag('div', ['class' => 'perfdatagraphs-grid']);
        $hasRows = false;
        foreach ($query->execute() as $object) {
            $hasRows = true;
            if ($kind === 'service') {
                $hostName = $object->host->display_name ?: $object->host->name;
                $serviceName = $object->display_name ?: $object->name;
                $chart = $this->createChart(
                    $object->host->name,
                    $object->name,
                    $object->checkcommand_name ?? '',
                    false,
                    false,
                    false
                );
                $heading = $hostName . ' : ' . $serviceName;
            } else {
                $hostName = $object->display_name ?: $object->name;
                $chart = $this->createChart(
                    $object->name,
                    $object->checkcommand_name ?? '',
                    $object->checkcommand_name ?? '',
                    true,
                    false,
                    false
                );
                $heading = $hostName;
            }

            $grid->add(Html::tag('article', ['class' => 'perfdatagraphs-grid-item'], [
                Html::tag('h2', $heading),
                $chart
            ]));
        }

        if (! $hasRows) {
            $grid->add(Html::tag('p', $this->translate('No graphs found matching the filter.')));
        }

        $this->addContent($grid);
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
