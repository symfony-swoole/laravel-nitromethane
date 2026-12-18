<?php

declare(strict_types=1);

namespace Nitromethane\Server;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Nitromethane\Coroutine\Context;
use Nitromethane\Events\TickReceived;
use Swoole\Timer;
use Throwable;

/**
 * Callbacks the first worker of the server runs every so many seconds: Nitro::tick('name', fn() => ...)
 * ->seconds(10). Each run is a scope of its own, as a request is.
 */
final class Ticks
{
    /**
     * @var array<string, Tick>
     */
    private static array $ticks = [];

    /**
     * @var list<int>
     */
    private static array $timers = [];

    public static function register(string $name, Closure $callback): Tick
    {
        return self::$ticks[$name] = new Tick($name, $callback);
    }

    /**
     * @return array<string, Tick>
     */
    public static function all(): array
    {
        return self::$ticks;
    }

    public static function start(Application $app): void
    {
        foreach (self::$ticks as $tick) {
            $run = static function () use ($app, $tick): void {
                Context::run(static fn() => Lifecycle::run(Lifecycle::KIND_TICK, $tick->name, static function () use ($app, $tick): void {
                    try {
                        $app['events']->dispatch(new TickReceived($app, $tick->name));
                        $app->call($tick->callback);
                    } catch (Throwable $exception) {
                        $app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)->report($exception);
                    }
                }), kind: 'tick');
            };

            if ($tick->immediate) {
                Timer::after(1, $run);
            }

            self::$timers[] = (int) Timer::tick(max(1, (int) round($tick->interval * 1000)), $run);
        }
    }

    public static function stop(): void
    {
        foreach (self::$timers as $timer) {
            Timer::clear($timer);
        }

        self::$timers = [];
    }

    public static function forget(): void
    {
        self::stop();
        self::$ticks = [];
    }
}
