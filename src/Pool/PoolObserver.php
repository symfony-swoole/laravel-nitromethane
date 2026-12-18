<?php

declare(strict_types=1);

namespace Nitromethane\Pool;

/**
 * Told when a pool hands a connection out and takes it back: for what tracks which coroutine uses an object - a
 * profiler, a concurrency checker - since a pooled connection serves one coroutine after another.
 */
interface PoolObserver
{
    public function borrowed(string $pool, mixed $connection): void;

    public function released(string $pool, mixed $connection): void;
}
