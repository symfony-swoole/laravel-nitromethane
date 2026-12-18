<?php

$config = require __DIR__ . '/../../../../config/nitro.php';

$config['leak_detection']['enabled'] = (bool) env('NITRO_LEAK_DETECTION', false);
$config['tables'] = ['votes:100' => ['count' => 'int']];

return $config;
