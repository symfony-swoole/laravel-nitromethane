<?php

declare(strict_types=1);

namespace Nitromethane\Pool;

use Closure;
use Nitromethane\Coroutine\Context;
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
 * The idle connections are a plain array: taking one and giving one back wait on nothing, so no other coroutine runs
 * in between, and a worker without coroutines (where a channel cannot be used at all) pools the same way. Only a
 * coroutine that finds every connection in use waits, on a channel of its own, until one is handed to it.
 *
 * @template T
 */
final class Pool
{
    /**
     * Idle connections, each with the time it was given back; the most recently given back last.
     *
     * @var list<array{T, float}>
     */
    private array $idle = [];

    /**
     * Coroutines waiting for a connection, the longest waiting first.
     *
     * @var array<int, Channel>
     */
    private array $waiting = [];

    private int $nextWaiter = 0;

    private int $open = 0;

    private int $borrowed = 0;

    /**
     * What a waiting coroutine is handed in place of a discarded connection.
     */
    private ?object $vacancy = null;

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
        while (($item = array_pop($this->idle)) !== null) {
            [$connection, $releasedAt] = $item;
            if ($this->idleTimeout > 0 && microtime(true) - $releasedAt > $this->idleTimeout) {
                $this->open--;

                continue;
            }

            return $this->handOut($connection);
        }

        // without coroutines one request runs at a time: there is nobody to wait for
        if ($this->open < $this->size || Context::coroutineId() <= 0) {
            $this->open++;

            try {
                $connection = $connect();
            } catch (Throwable $exception) {
                $this->open--;

                throw $exception;
            }

            return $this->handOut($connection);
        }

        $connection = $this->wait();
        if ($connection !== $this->vacancy) {
            return $this->handOut($connection);
        }

        // the place of a discarded connection, still counted as open: this coroutine opens the next one
        try {
            $connection = $connect();
        } catch (Throwable $exception) {
            $this->discardPlace();

            throw $exception;
        }

        return $this->handOut($connection);
    }

    /**
     * Gives a borrowed connection back: to the coroutine that has waited longest for one, or to the idle ones.
     *
     * @param T $connection
     */
    public function release(mixed $connection): void
    {
        $this->borrowed--;
        foreach (Pools::observers() as $observer) {
            $observer->released($this->name, $connection);
        }

        if ($this->handToWaiting($connection)) {
            return;
        }

        if (count($this->idle) >= $this->size) {
            $this->open--;

            return;
        }

        $this->idle[] = [$connection, microtime(true)];
    }

    /**
     * Forgets a borrowed connection that is not fit to be reused - lost, or replaced by a reconnect.
     */
    public function discard(): void
    {
        $this->borrowed--;
        $this->discardPlace();
    }

    /**
     * Lets go of the idle connections.
     */
    public function close(): void
    {
        $this->open -= count($this->idle);
        $this->idle = [];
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
            'idle' => count($this->idle),
        ];
    }

    /**
     * Waits until a coroutine gives a connection back.
     *
     * @return T
     */
    private function wait(): mixed
    {
        $channel = new Channel(1);
        $key = $this->nextWaiter++;
        $this->waiting[$key] = $channel;

        $connection = $channel->pop($this->waitTimeout);
        unset($this->waiting[$key]);

        if ($connection === false) {
            // handed over just as the wait ran out
            if (!$channel->isEmpty()) {
                return $channel->pop(0.001);
            }

            throw PoolExhausted::waited($this->name, $this->size, $this->waitTimeout);
        }

        return $connection;
    }

    private function discardPlace(): void
    {
        if (!$this->handToWaiting($this->vacancy ??= new \stdClass())) {
            $this->open--;
        }
    }

    private function handToWaiting(mixed $connection): bool
    {
        if ($this->waiting === []) {
            return false;
        }

        $key = array_key_first($this->waiting);
        $channel = $this->waiting[$key];
        unset($this->waiting[$key]);
        $channel->push($connection);

        return true;
    }

    /**
     * @param T $connection
     * @return T
     */
    private function handOut(mixed $connection): mixed
    {
        $this->borrowed++;
        foreach (Pools::observers() as $observer) {
            $observer->borrowed($this->name, $connection);
        }

        return $connection;
    }
}
