<?php

declare(strict_types=1);

namespace Nitromethane\Coroutine;

use Closure;
use Nitromethane\Coroutine\Exception\ConcurrentTimeout;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Throwable;

/**
 * Coroutines for application code.
 *
 * The payoff of running Laravel on coroutines: inside one request, wait on several HTTP calls, queries or anything
 * else that does I/O at the same time.
 *
 *     [$user, $orders] = Co::concurrent([
 *         fn() => Http::get('https://users.example/42')->json(),
 *         fn() => Order::where('user_id', 42)->get(),
 *     ]);
 *
 * Each callback runs in a coroutine of its own that sees the request - its container instances, the signed-in user,
 * the locale - and has its own database and Redis connections. Without coroutines (artisan, a test) the callbacks run
 * one after the other.
 */
final class Co
{
    /**
     * Runs the callbacks at the same time and returns their results, under the callbacks' own keys.
     *
     * When one throws, the others still run to the end, and the first exception is thrown then.
     *
     * @template TKey of array-key
     * @template TValue
     * @param array<TKey, Closure(): TValue> $callbacks
     * @param float|null $timeout seconds to wait for all of them; the callbacks still running are left to finish
     * @return array<TKey, TValue>
     */
    public static function concurrent(array $callbacks, ?float $timeout = null): array
    {
        if ($callbacks === []) {
            return [];
        }

        if (!self::inCoroutine()) {
            return array_map(static fn(Closure $callback): mixed => $callback(), $callbacks);
        }

        $parent = Context::current();
        $channel = new Channel(count($callbacks));

        foreach ($callbacks as $key => $callback) {
            Coroutine::create(static function () use ($key, $callback, $parent, $channel): void {
                $scope = Context::enter($parent, 'coroutine');

                try {
                    $channel->push([$key, true, $callback()]);
                } catch (Throwable $exception) {
                    $channel->push([$key, false, $exception]);
                } finally {
                    Context::leave($scope);
                }
            });
        }

        $results = [];
        $failure = null;
        $deadline = $timeout !== null ? microtime(true) + $timeout : null;

        for ($i = count($callbacks); $i > 0; $i--) {
            $wait = $deadline !== null ? max(0.001, $deadline - microtime(true)) : -1;
            $message = $channel->pop($wait);

            if ($message === false) {
                throw ConcurrentTimeout::after((float) $timeout, $i, count($callbacks));
            }

            [$key, $succeeded, $value] = $message;
            if ($succeeded) {
                $results[$key] = $value;
            } else {
                $failure ??= $value;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }

        $ordered = [];
        foreach (array_keys($callbacks) as $key) {
            $ordered[$key] = $results[$key];
        }

        return $ordered;
    }

    /**
     * Starts the callback in a coroutine of its own and returns at once. It sees the request it was started from,
     * with connections of its own. Without coroutines it runs right away.
     *
     * @return int the coroutine's id, or 0 without coroutines
     */
    public static function go(Closure $callback): int
    {
        if (!self::inCoroutine()) {
            $callback();

            return 0;
        }

        $parent = Context::current();

        return (int) Coroutine::create(static function () use ($callback, $parent): void {
            $scope = Context::enter($parent, 'coroutine');

            try {
                $callback();
            } finally {
                Context::leave($scope);
            }
        });
    }

    /**
     * Runs the callback when the current request (or coroutine) is done, after the response is sent.
     */
    public static function defer(Closure $callback): void
    {
        $scope = Context::current();
        if ($scope !== null) {
            $scope->defer(static fn() => $callback());

            return;
        }

        if (self::inCoroutine()) {
            Coroutine::defer($callback);

            return;
        }

        $callback();
    }

    /**
     * Waits without blocking the worker: other requests run in the meantime.
     */
    public static function sleep(float $seconds): void
    {
        if (self::inCoroutine()) {
            Engine::require()->sleep($seconds);

            return;
        }

        usleep((int) ($seconds * 1_000_000));
    }

    public static function id(): int
    {
        return Context::coroutineId();
    }

    public static function inCoroutine(): bool
    {
        return Context::coroutineId() > 0;
    }

    /**
     * Runs the callback while holding the named lock of this worker: no other coroutine of the worker runs a
     * callback under the same name until it returns. For the critical sections an application finds - a check and a
     * write with I/O between them.
     *
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    public static function critical(string $name, Closure $callback): mixed
    {
        return Mutex::named($name)->run($callback);
    }
}
