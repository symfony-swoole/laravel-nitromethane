<?php

declare(strict_types=1);

namespace Nitromethane\Tasks;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Laravel\SerializableClosure\SerializableClosure;
use Throwable;

/**
 * What a worker hands a task worker: a closure (serialized with its bound variables) or an object with a
 * handle() method, called with the container's dependency injection.
 */
final class TaskPayload
{
    private function __construct(
        private readonly ?SerializableClosure $closure,
        private readonly ?object $handler,
    ) {}

    public static function wrap(Closure|object $task): self
    {
        if ($task instanceof self) {
            return $task;
        }

        return $task instanceof Closure ? new self(new SerializableClosure($task), null) : new self(null, $task);
    }

    public function run(Application $app): mixed
    {
        if ($this->closure !== null) {
            return $app->call($this->closure->getClosure());
        }

        $handler = $this->handler;
        if ($handler !== null && method_exists($handler, 'handle')) {
            return $app->call([$handler, 'handle']);
        }

        return $handler !== null && is_callable($handler) ? $app->call($handler) : null;
    }

    /**
     * What a task that threw sends back, for the worker that waits on it to throw.
     */
    public static function failure(Throwable $exception): TaskFailure
    {
        return new TaskFailure($exception::class, $exception->getMessage(), $exception->getTraceAsString());
    }
}
