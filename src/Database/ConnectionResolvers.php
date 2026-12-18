<?php

declare(strict_types=1);

namespace Nitromethane\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Database\SqlServerConnection;
use Nitromethane\State\CoroutineLocal;

/**
 * Makes Laravel's connection factory build connections whose query state is per coroutine (BorrowsPdoFromPool).
 *
 * A driver the application registered a resolver of its own for is left alone - and reported, as it shares one PDO
 * between every request of a worker.
 */
final class ConnectionResolvers
{
    /**
     * What a query changes on a connection. Each coroutine starts from what the connection held when the worker
     * finished booting.
     */
    public const array ISOLATED = [
        'pdo',
        'readPdo',
        'transactions',
        'recordsModified',
        'readOnWriteConnection',
        'queryLog',
        'loggingQueries',
        'totalQueryDuration',
        'queryDurationHandlers',
        'pretending',
        'latestPdoTypeRetrieved',
    ];

    /**
     * @var array<string, class-string<Connection>>
     */
    public const array DRIVERS = [
        'mysql' => MySqlConnection::class,
        'mariadb' => MariaDbConnection::class,
        'pgsql' => PostgresConnection::class,
        'sqlite' => SQLiteConnection::class,
        'sqlsrv' => SqlServerConnection::class,
    ];

    /**
     * @return list<string> the drivers left alone because the application resolves them itself
     */
    public static function register(): array
    {
        $skipped = [];

        foreach (self::DRIVERS as $driver => $class) {
            if (!class_exists($class)) {
                continue;
            }

            $existing = Connection::getResolver($driver);
            if ($existing !== null) {
                if (!($existing instanceof \Closure && (new \ReflectionFunction($existing))->getClosureScopeClass()?->getName() === self::class)) {
                    $skipped[] = $driver;
                }

                continue;
            }

            Connection::resolverFor($driver, static function ($pdo, $database, $prefix, $config) use ($class) {
                $generated = self::classFor($class);

                return new $generated($pdo, $database, $prefix, $config);
            });
        }

        return $skipped;
    }

    /**
     * @param class-string<Connection> $class
     * @return class-string<Connection>
     */
    public static function classFor(string $class): string
    {
        return CoroutineLocal::classFor($class, self::ISOLATED, self::ISOLATED, [BorrowsPdoFromPool::class]);
    }
}
