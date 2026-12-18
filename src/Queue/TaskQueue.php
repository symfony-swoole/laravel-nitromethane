<?php

declare(strict_types=1);

namespace Nitromethane\Queue;

use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\Queue;
use Nitromethane\Tasks\Tasks;
use Swoole\Timer;

/**
 * The "nitro" queue connection: a job pushed is handed to one of the server's task workers and runs there, in a
 * coroutine of its own, right away - no Redis, no database, no queue:work process.
 *
 * What it does not do: survive a restart. A job waiting for its delay, or not yet run, is lost when the server stops.
 * It is for work that may be lost - sending a notification, warming a cache - not for payments.
 */
final class TaskQueue extends Queue implements QueueContract
{
    public function __construct(
        private readonly Tasks $tasks,
        private readonly string $default = 'default',
    ) {}

    public function size($queue = null)
    {
        return 0;
    }

    public function pendingSize($queue = null)
    {
        return 0;
    }

    public function delayedSize($queue = null)
    {
        return 0;
    }

    public function reservedSize($queue = null)
    {
        return 0;
    }

    public function creationTimeOfOldestPendingJob($queue = null)
    {
        return null;
    }

    public function push($job, $data = '', $queue = null)
    {
        return $this->enqueueUsing(
            $job,
            $this->createPayload($job, $queue ?? $this->default, $data),
            $queue,
            null,
            fn(string $payload, ?string $queue) => $this->pushRaw($payload, $queue),
        );
    }

    public function pushRaw($payload, $queue = null, array $options = [])
    {
        $this->tasks->dispatch(new RunQueuedJob($payload, $this->getConnectionName(), $queue ?? $this->default));

        return null;
    }

    public function later($delay, $job, $data = '', $queue = null)
    {
        $payload = $this->createPayload($job, $queue ?? $this->default, $data);
        $milliseconds = max(1, (int) round($this->secondsUntil($delay) * 1000));

        Timer::after($milliseconds, fn() => $this->pushRaw($payload, $queue));

        return null;
    }

    public function pop($queue = null)
    {
        return null;
    }
}
