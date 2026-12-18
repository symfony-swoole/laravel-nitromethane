<?php

declare(strict_types=1);

namespace Nitromethane\Pool;

use Closure;
use Nitromethane\Pool\Exception\PoolExhausted;
use Swoole\Coroutine\Channel;
use Throwable;

/**
 * Connections of one worker, handed to one coroutine at a time.
 *
 * A coroutine borrows one when it first needs it - its first query, its first Redis command - and the scope gives it
 * back when it ends. At most $size are open at once; a coroutine asking for one more waits until one is given back,
 * for up to $waitTimeout seconds. A connection idle for longer than $idleTimeout is closed rather than reused: the
 * server has probably closed it already.
 *
 * @template T
 */
final class Pool
{
    /**
     * Idle connections, each with the time it was given back.
     */
    private ?Channel $idle = null;

    private int $open = 0;

    private int $borrowed = 0;

    public function __construct(
        public readonly string $name,
        public readonly int $size = 10,
        public readonly float $waitTimeout = 3.0,
        public readonly float $idleTimeout = 60.0,
    ) {}

    /**
     * @param Closure(): T $connect makes a new connection when none is idle
     * @return T
     */
    public function borrow(Closure $connect): mixed
    {
        $idle = $this->idle ??= new Channel(max(1, $this->size));

        while (!$idle->isEmpty()) {
            $item = $idle->pop(0.001);
            if ($item === false) {
                break;
            }

            [$connection, $releasedAt] = $item;
            if ($this->idleTimeout > 0 && microtime(true) - $releasedAt > $this->idleTimeout) {
                $this->open--;

                continue;
            }

            $this->borrowed++;

            return $this->borrowed($connection);
        }

        if ($this->open < $this->size) {
            $this->open++;

            try {
                $connection = $connect();
            } catch (Throwable $exception) {
                $this->open--;

                throw $exception;
            }

            $this->borrowed++;

            return $this->borrowed($connection);
        }

        $item = $idle->pop($this->waitTimeout);
        if ($item === false) {
            throw PoolExhausted::waited($this->name, $this->size, $this->waitTimeout);
        }

        $this->borrowed++;

        return $this->borrowed($item[0]);
    }

    /**
     * Gives a borrowed connection back for the next coroutine.
     *
     * @param T $connection
     */
    public function release(mixed $connection): void
    {
        $this->borrowed--;
        foreach (Pools::observers() as $observer) {
            $observer->released($this->name, $connection);
        }

        $idle = $this->idle ??= new Channel(max(1, $this->size));

        if ($idle->length() >= $this->size) {
            $this->open--;

            return;
        }

        $idle->push([$connection, microtime(true)], 0.001);
    }

    /**
     * Forgets a borrowed connection that is not fit to be reused - lost, or replaced by a reconnect.
     */
    public function discard(): void
    {
        $this->borrowed--;
        $this->open--;
    }

    /**
     * @param T $connection
     * @return T
     */
    private function borrowed(mixed $connection): mixed
    {
        foreach (Pools::observers() as $observer) {
            $observer->borrowed($this->name, $connection);
        }

        return $connection;
    }

    /**
     * @return array{name: string, size: int, open: int, borrowed: int, idle: int}
     */
    public function stats(): array
    {
        return [
            'name' => $this->name,
            'size' => $this->size,
            'open' => $this->open,
            'borrowed' => $this->borrowed,
            'idle' => $this->idle?->length() ?? 0,
        ];
    }
}
