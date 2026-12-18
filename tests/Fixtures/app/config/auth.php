<?php

return [
    'defaults' => ['guard' => 'header', 'passwords' => 'users'],
    'guards' => [
        'header' => ['driver' => 'header-user'],
    ],
    'providers' => [],
];
