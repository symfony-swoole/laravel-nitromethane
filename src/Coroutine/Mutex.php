<?php

declare(strict_types=1);

namespace Nitromethane\Coroutine;

use Closure;
use Swoole\Coroutine\Channel;

/**
 * A lock for the coroutines of one worker, re-entrant for the coroutine holding it.
 *
 * Coroutines switch only where one waits on I/O, so code without I/O between a check and a write needs no lock. This
 * is for the code that has some: compiling a view, filling a cache on first use.
 */
final class Mutex
{
    /**
     * @var array<string, self>
     */
    private static array $named = [];

    private ?Channel $channel = null;

    private int $owner = 0;

    private int $depth = 0;

    public static function named(string $name): self
    {
        return self::$named[$name] ??= new self();
    }

    /**
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    public function run(Closure $callback): mixed
    {
        $this->acquire();

        try {
            return $callback();
        } finally {
            $this->release();
        }
    }

    public function acquire(): void
    {
        $cid = Context::coroutineId();
        if ($cid <= 0) {
            return;
        }

        if ($this->owner === $cid) {
            $this->depth++;

            return;
        }

        $this->channel ??= new Channel(1);
        $this->channel->push(true);
        $this->owner = $cid;
        $this->depth = 1;
    }

    public function release(): void
    {
        $cid = Context::coroutineId();
        if ($cid <= 0 || $this->owner !== $cid) {
            return;
        }

        if (--$this->depth > 0) {
            return;
        }

        $this->owner = 0;
        $this->channel?->pop();
    }

    public function isHeld(): bool
    {
        return $this->owner !== 0;
    }
}
