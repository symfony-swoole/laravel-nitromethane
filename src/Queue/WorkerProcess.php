<?php

declare(strict_types=1);

namespace Nitromethane\Queue;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use Nitromethane\Coroutine\Engine;
use Nitromethane\HttpClient\KeptConnections;
use Nitromethane\Pool\Pools;
use Nitromethane\Runtime\CoroutineRuntime;
use RuntimeException;
use Swoole\Runtime;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Terminal;
use Throwable;

/**
 * The process of nitro:work: the application booted as a worker of the server boots it, and an artisan command run
 * in coroutines.
 */
final class WorkerProcess
{
    /**
     * Queue drivers whose jobs may be taken in one coroutine and finished in another: each gets a connection of its
     * own from the worker's pools.
     */
    private const array DRIVERS = ['redis', 'database'];

    private static bool $running = false;

    /**
     * Whether this is a process bin/nitro-worker booted.
     */
    public static function isRunning(): bool
    {
        return self::$running;
    }

    /**
     * Why jobs of the connection cannot be handled in coroutines, if they cannot.
     */
    public static function problemWith(Repository $config, string $connection): ?string
    {
        $driver = $config->get("queue.connections.{$connection}.driver");

        if ($driver === null) {
            return sprintf('The queue connection "%s" is not configured.', $connection);
        }

        if (!in_array($driver, self::DRIVERS, true)) {
            return sprintf('nitro:work handles jobs of "redis" and "database" queues; "%s" is a "%s" one. Use queue:work.', $connection, $driver);
        }

        if ($driver === 'redis' && $config->get('database.redis.client', 'phpredis') !== 'phpredis') {
            return 'nitro:work needs phpredis: the jobs of one process would share a single Predis connection.';
        }

        return null;
    }

    /**
     * Replaces the running process with one that runs the same command in coroutines, under the same pid: a
     * supervisor's signals reach it.
     */
    public static function replaceThisOne(string $basePath, InputInterface $input): never
    {
        $tokens = method_exists($input, 'getRawTokens') ? $input->getRawTokens() : (new StringInput((string) $input))->getRawTokens();

        pcntl_exec(PHP_BINARY, [dirname(__DIR__, 2) . '/bin/nitro-worker', $basePath, ...$tokens]);

        throw new RuntimeException('The worker process could not be started: ' . pcntl_strerror(pcntl_get_last_error()));
    }

    /**
     * Boots the application under the base path and runs the command, in place of artisan.
     *
     * @return int the command's exit status
     */
    public static function run(string $basePath, InputInterface $input): int
    {
        self::$running = true;

        $app = CoroutineRuntime::ensureCoroutineApplication(require rtrim($basePath, '/') . '/bootstrap/app.php');
        $runtime = new CoroutineRuntime();
        $runtime->install($app);

        $kernel = $app->make(Kernel::class);
        $kernel->bootstrap();

        // shared by all jobs, rather than resolved by each for itself
        foreach (['redis', 'queue', 'queue.failer', \Illuminate\Contracts\Bus\Dispatcher::class] as $service) {
            if ($app->bound($service)) {
                $app->make($service);
            }
        }

        $runtime->seal($app);
        foreach ($runtime->warnings() as $warning) {
            fwrite(STDERR, "[nitromethane] {$warning}\n");
        }

        $status = $kernel->handle($input, new ConsoleOutput());
        $kernel->terminate($input, $status);

        return $status;
    }

    /**
     * Runs the callback in coroutines, with blocking functions yielding and the pools sized for that many jobs.
     *
     * @param array<string, mixed> $config config/nitro.php's values
     */
    public static function runInCoroutines(array $config, int $concurrency, Closure $callback): mixed
    {
        Pools::configure(
            ['size' => $concurrency + 1, 'wait_timeout' => (float) ($config['queue']['wait_timeout'] ?? 60.0)],
            (array) ($config['pools']['connections'] ?? []),
        );

        // asks the terminal once, with a process of its own, before that would yield in the middle of a line
        (new Terminal())->getWidth();

        $engine = Engine::require();
        $result = $failure = null;
        $engine->enableHooks((int) ($config['hook_flags'] ?? $engine->allHooks()));

        try {
            $engine->run(static function () use ($callback, &$result, &$failure): void {
                try {
                    $result = $callback();
                } catch (Throwable $exception) {
                    $failure = $exception;
                } finally {
                    // while there is still an event loop to close them in
                    KeptConnections::close();
                }
            });
        } finally {
            $engine->enableHooks(0);
        }

        if ($failure !== null) {
            throw $failure;
        }

        return $result;
    }
}
