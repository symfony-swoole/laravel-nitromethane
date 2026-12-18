<?php

declare(strict_types=1);

namespace Nitromethane\Database;

use Closure;
use Nitromethane\Coroutine\Context;
use Nitromethane\Coroutine\Scope;
use Nitromethane\Pool\Pools;
use PDO;
use Throwable;

/**
 * A database connection whose PDO is borrowed from the worker's pool by each coroutine that queries, and given back
 * when the coroutine's scope ends.
 *
 * The connection object itself - its grammar, its configuration, its event dispatcher - is one per worker, as
 * Laravel makes it. Its PDO, its read PDO, its transaction level and the rest of what a query changes are
 * coroutine-local and isolated (ConnectionResolvers), so a cache store, a queue or a session handler that holds the
 * connection object is safe to share.
 *
 * A PDO given back inside a transaction - the request failed before it committed - is rolled back first, and dropped
 * if that fails. Outside a scope (artisan, booting the worker) the connection behaves as Laravel's.
 *
 * @mixin \Illuminate\Database\Connection
 */
trait BorrowsPdoFromPool
{
    public function getPdo()
    {
        $scope = Context::current();
        if ($scope !== null && $this->pdo instanceof Closure) {
            $this->pdo = $this->nitroBorrowPdo('pdo', 'write', $this->pdo, $scope);
        }

        return parent::getPdo();
    }

    public function getReadPdo()
    {
        $scope = Context::current();
        if ($scope !== null && $this->readPdo instanceof Closure && $this->transactions === 0
            && !$this->readOnWriteConnection && !($this->recordsModified && $this->getConfig('sticky'))) {
            $this->readPdo = $this->nitroBorrowPdo('readPdo', 'read', $this->readPdo, $scope);
        }

        return parent::getReadPdo();
    }

    private function nitroBorrowPdo(string $property, string $type, Closure $connect, Scope $scope): mixed
    {
        $pool = Pools::get(sprintf('database.%s.%s', $this->getName() ?? 'default', $type));
        $pdo = $pool->borrow($connect);

        $scope->defer(function () use ($pool, $pdo, $property): void {
            // replaced by a reconnect, or disconnected: not this coroutine's any more
            if ($this->{$property} !== $pdo) {
                $pool->discard();

                return;
            }

            if ($pdo instanceof PDO) {
                try {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                } catch (Throwable) {
                    $pool->discard();

                    return;
                }
            }

            $pool->release($pdo);
        });

        return $pdo;
    }
}
