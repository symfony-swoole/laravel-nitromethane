<?php

declare(strict_types=1);

namespace Nitromethane\Redis;

use Illuminate\Redis\Connections\PhpRedisClusterConnection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Nitromethane\State\CoroutineLocal;

/**
 * The Redis manager's, so that each phpredis connection it makes keeps a client per coroutine
 * (BorrowsRedisClientFromPool). Predis connections are left as they are, and shared.
 *
 * @mixin \Illuminate\Redis\RedisManager
 */
trait PoolsRedisConnections
{
    protected function configure($connection, $name)
    {
        $connection = parent::configure($connection, $name);

        if ($connection instanceof PhpRedisConnection || $connection instanceof PhpRedisClusterConnection) {
            $connection = CoroutineLocal::upgrade($connection, ['client'], ['client'], [], [BorrowsRedisClientFromPool::class]);
        }

        return $connection;
    }
}
