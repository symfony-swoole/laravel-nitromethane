<?php

declare(strict_types=1);

namespace Nitromethane\Pool;

/**
 * The pools of the worker, by name, with the sizes config/nitro.php gives them.
 */
final class Pools
{
    /**
     * @var array<string, Pool<mixed>>
     */
    private static array $pools = [];

    /**
     * @var array<string, array{size?: int, wait_timeout?: float, idle_timeout?: float}>
     */
    private static array $config = [];

    /**
     * @var array{size?: int, wait_timeout?: float, idle_timeout?: float}
     */
    private static array $defaults = ['size' => 10, 'wait_timeout' => 3.0, 'idle_timeout' => 60.0];

    /**
     * @var list<PoolObserver>
     */
    private static array $observers = [];

    public static function observe(PoolObserver $observer): void
    {
        self::$observers[] = $observer;
    }

    /**
     * @return list<PoolObserver>
     */
    public static function observers(): array
    {
        return self::$observers;
    }

    /**
     * @param array{size?: int, wait_timeout?: float, idle_timeout?: float} $defaults
     * @param array<string, array{size?: int, wait_timeout?: float, idle_timeout?: float}> $pools by name, such as
     *        "database.mysql" or "redis.default"
     */
    public static function configure(array $defaults, array $pools = []): void
    {
        self::$defaults = [...self::$defaults, ...$defaults];
        self::$config = $pools;
    }

    /**
     * @param array{size?: int, wait_timeout?: float, idle_timeout?: float} $defaults what this kind of pool needs when
     *        config/nitro.php says nothing of it
     * @return Pool<mixed>
     */
    public static function get(string $name, array $defaults = []): Pool
    {
        if (isset(self::$pools[$name])) {
            return self::$pools[$name];
        }

        // "database.mysql.read" takes what is configured for it, or for "database.mysql"
        $parent = str_contains($name, '.') ? substr($name, 0, (int) strrpos($name, '.')) : $name;
        $config = [...self::$defaults, ...$defaults, ...(self::$config[$name] ?? self::$config[$parent] ?? [])];

        return self::$pools[$name] = new Pool(
            $name,
            (int) $config['size'],
            (float) $config['wait_timeout'],
            (float) $config['idle_timeout'],
        );
    }

    /**
     * @return list<array{name: string, size: int, open: int, borrowed: int, idle: int}>
     */
    public static function stats(): array
    {
        return array_values(array_map(static fn(Pool $pool): array => $pool->stats(), self::$pools));
    }

    /**
     * Lets go of every idle connection.
     */
    public static function close(): void
    {
        foreach (self::$pools as $pool) {
            $pool->close();
        }
    }

    public static function reset(): void
    {
        SharedClients::reset();
        self::$pools = [];
        self::$observers = [];
    }
}
