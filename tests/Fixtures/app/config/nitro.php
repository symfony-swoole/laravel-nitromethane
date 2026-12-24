<?php

$config = require __DIR__ . '/../../../../config/nitro.php';

$config['leak_detection']['enabled'] = (bool) env('NITRO_LEAK_DETECTION', false);
$config['tables'] = ['votes:100' => ['count' => 'int']];

if (env('NITRO_TEST_DATABASE_POOL')) {
    $config['pools']['connections']['database.mysql'] = ['size' => (int) env('NITRO_TEST_DATABASE_POOL')];
}

return $config;
