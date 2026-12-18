<?php

return ['default' => env('LOG_CHANNEL', 'stderr'), 'channels' => ['stderr' => ['driver' => 'monolog', 'handler' => Monolog\Handler\StreamHandler::class, 'with' => ['stream' => 'php://stderr'], 'level' => 'debug'], 'null' => ['driver' => 'monolog', 'handler' => Monolog\Handler\NullHandler::class]]];
