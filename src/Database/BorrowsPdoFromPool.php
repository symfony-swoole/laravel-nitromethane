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
    /**
     * The closures that open this connection's PDOs, kept once seen: a connection used outside any request - a
     * migration as the worker boots, a test's setup - replaces its closure with the PDO it opened, and every request
     * still has to open (or borrow) a PDO of its own.
     *
     * @var array<string, Closure>
     */
    private array $nitroConnectors = [];

    protected function nitroInitialize(string $name, Scope $scope): mixed
    {
        if ($name !== 'pdo' && $name !== 'readPdo') {
            return $this->nitroPristine($name);
        }

        $base = $this->nitroBaseState()[$name] ?? null;
        if ($base instanceof Closure) {
            $this->nitroConnectors[$name] ??= $base;
        }

        return $this->nitroConnectors[$name] ?? null;
    }

    public function setPdo($pdo)
    {
        if ($pdo instanceof Closure) {
            $this->nitroConnectors['pdo'] = $pdo;
        }

        return parent::setPdo($pdo);
    }

    public function setReadPdo($pdo)
    {
        if ($pdo instanceof Closure) {
            $this->nitroConnectors['readPdo'] = $pdo;
        }

        return parent::setReadPdo($pdo);
    }

    public function getPdo()
    {
        if ($this->pdo instanceof Closure) {
            $this->nitroConnectors['pdo'] ??= $this->pdo;
        }

        $scope = Context::current();
        if ($scope !== null && $this->pdo instanceof Closure) {
            $this->pdo = $this->nitroBorrowPdo('pdo', 'write', $this->pdo, $scope);
        }

        return parent::getPdo();
    }

    public function getReadPdo()
    {
        if ($this->readPdo instanceof Closure) {
            $this->nitroConnectors['readPdo'] ??= $this->readPdo;
        }

        $scope = Context::current();
        if ($scope !== null && $this->readPdo instanceof Closure && $this->transactions === 0
            && !$this->readOnWriteConnection && !($this->recordsModified && $this->getConfig('sticky'))) {
            $this->readPdo = $this->nitroBorrowPdo('readPdo', 'read', $this->readPdo, $scope);
        }

        return parent::getReadPdo();
    }

    private function nitroBorrowPdo(string $property, string $type, Closure $connect, Scope $scope): mixed
    {
        // SQLite takes one writer at a time, and a coroutine waiting on its lock blocks the whole worker - the one
        // holding it can never finish. One connection per worker: the others wait in the pool, which yields.
        $pool = Pools::get(
            sprintf('database.%s.%s', $this->getName() ?? 'default', $type),
            $this->getDriverName() === 'sqlite' ? ['size' => 1, 'wait_timeout' => 30.0] : [],
        );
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
