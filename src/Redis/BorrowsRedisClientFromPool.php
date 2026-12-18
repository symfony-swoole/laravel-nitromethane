<?php

declare(strict_types=1);

namespace Nitromethane\Redis;

use Nitromethane\Coroutine\Scope;
use Nitromethane\Pool\Pools;

/**
 * A Redis connection whose client each coroutine borrows from the worker's pool, made by the connection's own
 * connector, and gives back when its scope ends. One phpredis client cannot serve two coroutines: the second one's
 * command would read the first one's reply.
 *
 * @mixin \Illuminate\Redis\Connections\PhpRedisConnection
 */
trait BorrowsRedisClientFromPool
{
    protected function nitroInitialize(string $name, Scope $scope): mixed
    {
        if ($name !== 'client' || !is_callable($this->connector ?? null)) {
            return $this->nitroPristine($name);
        }

        $pool = Pools::get('redis.' . ($this->getName() ?? 'default'));
        $client = $pool->borrow(fn() => ($this->connector)());

        $scope->defer(function () use ($pool, $client): void {
            if ($this->client !== $client) {
                $pool->discard();

                return;
            }

            $pool->release($client);
        });

        return $client;
    }
}
