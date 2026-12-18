<?php

declare(strict_types=1);

namespace Nitromethane\Queue;

use Illuminate\Contracts\Container\Container;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Nitromethane\Tasks\Tasks;

final readonly class TaskConnector implements ConnectorInterface
{
    public function __construct(private Container $app) {}

    public function connect(array $config)
    {
        return new TaskQueue(new Tasks($this->app), (string) ($config['queue'] ?? 'default'));
    }
}
