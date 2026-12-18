<?php

return ['default' => env('CACHE_STORE', 'array'), 'stores' => ['array' => ['driver' => 'array', 'serialize' => false], 'file' => ['driver' => 'file', 'path' => storage_path('framework/cache/data')], 'redis' => ['driver' => 'redis', 'connection' => 'cache'], 'database' => ['driver' => 'database', 'table' => 'cache'], 'nitro' => ['driver' => 'nitro']], 'prefix' => 'nitro_'];
