<?php

/** @var $this \Icinga\Application\Modules\Module */

$this->provideHook('icingadb/IcingadbSupport');
$this->provideHook('icingadb/ServiceDetailExtension');
$this->provideHook('icingadb/HostDetailExtension');

$this->provideHook('monitoring/DetailviewExtension');

$perfGraphsMenu = $this->menuSection('PerfGraphs', [
    'url' => 'perfdatagraphs/perfdatagraphs',
    'priority' => 80
]);

$perfGraphsMenu->add('Hosts', [
    'url' => 'perfdatagraphs/perfdatagraphs?type=host',
    'icon' => 'forward',
    'priority' => 10
]);

$perfGraphsMenu->add('Services', [
    'url' => 'perfdatagraphs/perfdatagraphs?type=service',
    'icon' => 'forward',
    'priority' => 20
]);
