<?php

declare(strict_types=1);

namespace Nitromethane\Server;

use Closure;

/**
 * Wrappers around each unit of work a worker does - a request, a task, a tick, a queued job - each in its own scope.
 *
 * For what needs to see a unit of work whole, from inside its coroutine: an APM transaction, a profiler, a trace.
 * A wrapper registered while the worker boots (a service provider's boot()) wraps everything the worker does after:
 *
 *     Lifecycle::wrap(function (string $kind, string $name, Closure $next) {
 *         $transaction = Apm::begin($name, $kind);
 *         try {
 *             return $next();
 *         } finally {
 *             $transaction->end();
 *         }
 *     });
 *
 * $kind is one of the KIND_ constants; $name is what the unit is until something names it better: "GET /orders/7" for
 * a request (the route is matched later), the task's or the job's class, the tick's name.
 */
final class Lifecycle
{
    public const string KIND_REQUEST = 'request';
    public const string KIND_TASK = 'task';
    public const string KIND_TICK = 'tick';
    public const string KIND_MESSAGE = 'message';

    /**
     * @var list<Closure(string, string, Closure(): mixed): mixed>
     */
    private static array $wrappers = [];

    /**
     * @param Closure(string $kind, string $name, Closure(): mixed $next): mixed $wrapper
     */
    public static function wrap(Closure $wrapper): void
    {
        self::$wrappers[] = $wrapper;
    }

    /**
     * Runs the unit of work through every wrapper, the first registered outermost.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public static function run(string $kind, string $name, Closure $work): mixed
    {
        $next = $work;
        foreach (array_reverse(self::$wrappers) as $wrapper) {
            $inner = $next;
            $next = static fn() => $wrapper($kind, $name, $inner);
        }

        return $next();
    }

    public static function forget(): void
    {
        self::$wrappers = [];
    }
}
