<?php

declare(strict_types=1);

namespace Nitromethane\Queue;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\Jobs\SyncJob;
use Nitromethane\Server\Lifecycle;
use Throwable;

/**
 * A job of the "nitro" queue connection, as a task worker runs it.
 */
final readonly class RunQueuedJob
{
    public function __construct(
        public string $payload,
        public string $connection,
        public string $queue,
    ) {}

    public function handle(Container $container): void
    {
        Lifecycle::run(Lifecycle::KIND_MESSAGE, $this->name(), function () use ($container): void {
            $job = new SyncJob($container, $this->payload, $this->connection, $this->queue);

            try {
                $job->fire();
            } catch (Throwable $exception) {
                $container->make(ExceptionHandler::class)->report($exception);
                $job->fail($exception);
            }
        });
    }

    /**
     * The job's display name, as Laravel's queue workers name it.
     */
    public function name(): string
    {
        $payload = json_decode($this->payload, true);

        return is_array($payload) && is_string($payload['displayName'] ?? null) ? $payload['displayName'] : 'job';
    }
}
