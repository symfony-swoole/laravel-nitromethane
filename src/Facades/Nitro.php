<?php

declare(strict_types=1);

namespace Nitromethane\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static array concurrently(array $callbacks, ?float $timeout = null)
 * @method static void defer(\Closure $callback)
 * @method static \Nitromethane\Tasks\Tasks tasks()
 * @method static \Nitromethane\Server\Tick tick(string $name, \Closure $callback)
 * @method static \Swoole\Table table(string $name)
 * @method static bool serving()
 * @method static \Swoole\Http\Server|null server()
 * @method static bool inCoroutine()
 * @method static bool inScope()
 * @method static \Nitromethane\Coroutine\Engine|null engine()
 * @method static array pools()
 *
 * @see \Nitromethane\Nitro
 */
final class Nitro extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Nitromethane\Nitro::class;
    }
}
