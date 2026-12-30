<?php

declare(strict_types=1);

namespace Nitromethane\Filesystem;

use Nitromethane\Coroutine\Context;
use Nitromethane\Pool\Pools;
use Nitromethane\Pool\SharedClients;

/**
 * The filesystem manager's, so that a disk with a client of its own - a cloud or FTP disk - is borrowed by each
 * request that uses it and given back when it ends, rather than built anew.
 *
 * @mixin \Illuminate\Filesystem\FilesystemManager
 */
trait PoolsDisks
{
    protected function get($name)
    {
        $scope = Context::current();

        if ($scope === null || isset($this->disks[$name])) {
            return parent::get($name);
        }

        $config = $this->getConfig($name);
        $pool = SharedClients::poolsDisk((string) ($config['driver'] ?? ''))
            ? SharedClients::poolName('filesystem', $name, $config)
            : null;

        if ($pool === null) {
            return parent::get($name);
        }

        // held for the whole request, and cheap to keep: many more than there are database connections
        $pool = Pools::get($pool, ['size' => 100]);
        $disk = $pool->borrow(fn() => $this->resolve($name));
        $scope->defer(static fn() => $pool->release($disk));

        return $disk;
    }
}
