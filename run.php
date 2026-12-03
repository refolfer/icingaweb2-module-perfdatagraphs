<?php

/** @var $this \Icinga\Application\Modules\Module */

$this->provideHook('icingadb/IcingadbSupport');
$this->provideHook('icingadb/ServiceDetailExtension');
$this->provideHook('icingadb/HostDetailExtension');

$this->provideHook('monitoring/DetailviewExtension');

$this->menuSection('PerfGraphs')
    ->add('Hosts', [
        'url' => 'perfdatagraphs/perfdatagraphs?type=host',
        'icon' => 'server'
    ])
    ->add('Services', [
        'url' => 'perfdatagraphs/perfdatagraphs?type=service',
        'icon' => 'chart-area'
    ]);
