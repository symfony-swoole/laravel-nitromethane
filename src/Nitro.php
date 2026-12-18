<?php

declare(strict_types=1);

namespace Nitromethane;

use Closure;
use Illuminate\Contracts\Container\Container;
use Nitromethane\Coroutine\Co;
use Nitromethane\Coroutine\Context;
use Nitromethane\Coroutine\Engine;
use Nitromethane\Pool\Pools;
use Nitromethane\Server\Tables;
use Nitromethane\Server\Tick;
use Nitromethane\Server\Ticks;
use Nitromethane\Tasks\Tasks;
use Swoole\Http\Server;
use Swoole\Table;

/**
 * What the application uses of the server: Nitro::concurrently(), tasks, ticks, tables. The Nitro facade's root.
 */
final class Nitro
{
    public function __construct(private readonly Container $app) {}

    /**
     * Runs the callbacks at the same time, in coroutines that see the current request (Co::concurrent()).
     *
     * @param array<array-key, Closure> $callbacks
     * @return array<array-key, mixed>
     */
    public function concurrently(array $callbacks, ?float $timeout = null): array
    {
        return Co::concurrent($callbacks, $timeout);
    }

    /**
     * Runs the callback after the response of the current request is sent.
     */
    public function defer(Closure $callback): void
    {
        Co::defer($callback);
    }

    /**
     * Hands work to the server's task workers.
     */
    public function tasks(): Tasks
    {
        return new Tasks($this->app);
    }

    /**
     * Registers a callback the server's first worker runs every so many seconds.
     */
    public function tick(string $name, Closure $callback): Tick
    {
        return Ticks::register($name, $callback);
    }

    public function table(string $name): Table
    {
        return Tables::get($name);
    }

    /**
     * Whether this runs in a server's worker.
     */
    public function serving(): bool
    {
        return $this->app->bound('nitro.server');
    }

    public function server(): ?Server
    {
        return $this->serving() ? $this->app->make('nitro.server') : null;
    }

    public function inCoroutine(): bool
    {
        return Co::inCoroutine();
    }

    /**
     * Whether the running code belongs to a request (or a task, a tick, a coroutine they started).
     */
    public function inScope(): bool
    {
        return Context::current() !== null;
    }

    public function engine(): ?Engine
    {
        return Engine::detect();
    }

    /**
     * @return list<array{name: string, size: int, open: int, borrowed: int, idle: int}>
     */
    public function pools(): array
    {
        return Pools::stats();
    }
}
