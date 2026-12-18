<?php

declare(strict_types=1);

namespace Nitromethane\Server;

use InvalidArgumentException;
use Swoole\Table;

/**
 * Swoole tables: rows in memory shared by every worker of the server, made before the workers fork.
 */
final class Tables
{
    public const string CACHE = 'nitro_cache';

    /**
     * @var array<string, Table>
     */
    private static array $tables = [];

    /**
     * @param array<string, array<string, string>> $tables "name:rows" => [column => "type:size"]
     * @param array{rows?: int, bytes?: int} $cache the table behind the "nitro" cache store
     */
    public static function create(array $tables, array $cache = []): void
    {
        foreach ($tables as $definition => $columns) {
            [$name, $rows] = array_pad(explode(':', (string) $definition, 2), 2, '1000');
            $table = new Table((int) $rows);

            foreach ($columns as $column => $type) {
                [$kind, $size] = array_pad(explode(':', (string) $type, 2), 2, null);
                $table->column($column, match ($kind) {
                    'string' => Table::TYPE_STRING,
                    'int' => Table::TYPE_INT,
                    'float' => Table::TYPE_FLOAT,
                    default => throw new InvalidArgumentException(sprintf('Table column type "%s" is not one of string, int and float.', $kind)),
                }, (int) ($size ?? ($kind === 'string' ? 1000 : 8)));
            }

            $table->create();
            self::$tables[$name] = $table;
        }

        $rows = (int) ($cache['rows'] ?? 0);
        if ($rows > 0) {
            $table = new Table($rows);
            $table->column('value', Table::TYPE_STRING, max(64, (int) ($cache['bytes'] ?? 10000)));
            $table->column('expiration', Table::TYPE_INT);
            $table->create();
            self::$tables[self::CACHE] = $table;
        }
    }

    public static function get(string $name): Table
    {
        return self::$tables[$name] ?? throw new InvalidArgumentException(sprintf(
            'There is no table "%s": declare it in config/nitro.php (tables), and serve with nitro:start.',
            $name,
        ));
    }

    public static function has(string $name): bool
    {
        return isset(self::$tables[$name]);
    }
}
