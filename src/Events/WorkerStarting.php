<?php

declare(strict_types=1);

namespace Nitromethane\Events;

use Illuminate\Contracts\Foundation\Application;

/**
 * A worker has booted the application and is about to serve. Listeners run outside any request: what they resolve
 * or set is shared by every request of the worker.
 */
final readonly class WorkerStarting
{
    public function __construct(
        public Application $app,
        public int $workerId,
        public bool $isTaskWorker,
    ) {}
}
