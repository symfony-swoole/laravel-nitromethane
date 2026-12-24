<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Queue;

use Nitromethane\Coroutine\Engine;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Redis;
use Symfony\Component\Process\Exception\LogicException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

/**
 * php artisan nitro:work, as a supervisor runs it, on real queues.
 */
final class WorkerTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/app';

    private Redis $redis;

    private PDO $database;

    private string $queue;

    protected function setUp(): void
    {
        if (Engine::detect() === null || getenv('NITRO_TEST_REDIS') !== '1' || getenv('NITRO_TEST_MYSQL') !== '1') {
            self::markTestSkipped('Needs OpenSwoole or Swoole, NITRO_TEST_REDIS=1 and NITRO_TEST_MYSQL=1.');
        }

        $this->queue = 'probe-' . bin2hex(random_bytes(8));
        $this->redis = new Redis();
        $this->redis->connect(getenv('REDIS_HOST') ?: 'redis');
        $this->database = new PDO(sprintf('mysql:host=%s;dbname=nitro', getenv('DB_HOST') ?: 'mysql'), 'nitro', 'nitro');
        $this->database->exec('create table if not exists jobs (id bigint unsigned auto_increment primary key, queue varchar(255) not null, payload longtext not null,
            attempts tinyint unsigned not null, reserved_at int unsigned null, available_at int unsigned not null, created_at int unsigned not null, index (queue))');
        $this->database->exec('create table if not exists failed_jobs (id bigint unsigned auto_increment primary key, uuid varchar(255) not null unique, connection text not null,
            queue text not null, payload longtext not null, exception longtext not null, failed_at timestamp not null default current_timestamp)');
        $this->database->exec('truncate jobs');
        $this->database->exec('truncate failed_jobs');
    }

    #[TestWith(['redis'])]
    #[TestWith(['database'])]
    public function test_jobs_run_at_the_same_time_each_once_and_with_state_of_its_own(string $connection): void
    {
        $this->dispatch($connection, 30);

        $started = microtime(true);
        $worker = $this->work($connection, '--concurrency=10', '--stop-when-empty');
        self::assertSame(0, $worker->wait(), $this->outputOf($worker));

        $done = $this->done();
        self::assertSame(range(1, 30), $this->numbers($done));
        self::assertSame(10, max(array_column($done, 'overlap')), 'As many at once as asked for, and no more.');
        self::assertLessThan(30 * 0.2, microtime(true) - $started, 'Faster than one after another.');

        foreach ($done as $job) {
            self::assertSame($job['number'], $job['context']);
            self::assertSame('l' . $job['number'], $job['locale']);
            self::assertTrue($job['same connection']);
            self::assertSame(1, $job['attempt']);
        }

        self::assertSame(30, substr_count($worker->getOutput(), 'DONE'), $this->outputOf($worker));
        self::assertSame(0, $this->left($connection));
    }

    public function test_jobs_wait_for_a_connection_when_the_pool_is_smaller(): void
    {
        $this->dispatch('redis', 12, 'query');

        $worker = $this->work('redis', '--concurrency=12', '--stop-when-empty', env: ['NITRO_TEST_DATABASE_POOL' => '3']);
        self::assertSame(0, $worker->wait(), $this->outputOf($worker));
        self::assertSame(range(1, 12), $this->numbers($this->done()));
        self::assertSame([], $this->failed());
    }

    public function test_a_job_that_fails_is_retried_then_recorded_and_the_others_go_on(): void
    {
        $this->dispatch('redis', 1, 'fail');
        $this->dispatch('redis', 5, from: 2);

        $worker = $this->work('redis', '--concurrency=6', '--tries=2', '--stop-when-empty');
        self::assertSame(0, $worker->wait(), $this->outputOf($worker));

        self::assertSame(range(2, 6), $this->numbers($this->done()));
        self::assertSame([['number' => 1, 'message' => 'Job 1 fails.']], $this->failed());
        self::assertSame(1, $this->recordedAsFailed());
        self::assertSame(2, substr_count($worker->getOutput(), 'FAIL'), $this->outputOf($worker));
        self::assertSame(0, $this->left('redis'));
    }

    public function test_a_job_that_takes_too_long_ends_the_worker_once_the_others_are_done(): void
    {
        $this->dispatch('redis', 1, seconds: 30);
        $this->dispatch('redis', 3, from: 2, seconds: 1.5);
        $this->dispatch('redis', 1, from: 5, seconds: 1.5);

        $started = microtime(true);
        $worker = $this->work('redis', '--concurrency=4', '--timeout=2');
        self::assertTrue($this->killedItself($worker), $this->outputOf($worker));

        self::assertLessThan(15, microtime(true) - $started);
        self::assertSame([2, 3, 4, 5], $this->numbers($this->done()));
        self::assertSame([1], array_column($this->failed(), 'number'));
        self::assertSame(1, $this->recordedAsFailed());
    }

    public function test_a_job_that_keeps_the_process_busy_for_too_long_ends_it(): void
    {
        $this->dispatch('redis', 1, 'compute', seconds: 40);

        $started = microtime(true);
        $worker = $this->work('redis', '--concurrency=4', '--timeout=1');
        self::assertTrue($this->killedItself($worker), $this->outputOf($worker));

        self::assertLessThan(20, microtime(true) - $started);
        self::assertSame([], $this->done());
    }

    public function test_a_worker_told_to_stop_finishes_its_jobs_and_takes_no_more(): void
    {
        $this->dispatch('redis', 20, seconds: 2);

        $worker = $this->work('redis', '--concurrency=5');
        $this->until(fn(): bool => substr_count($worker->getOutput(), 'RUNNING') === 5, $worker);
        $worker->signal(SIGTERM);

        self::assertSame(0, $worker->wait(), $this->outputOf($worker));
        self::assertCount(5, $this->done(), $this->outputOf($worker));
        self::assertSame(15, $this->left('redis'));
    }

    public function test_signals_that_come_while_jobs_run_do_not_disturb_them(): void
    {
        $this->dispatch('redis', 60, seconds: 0.05);

        $worker = $this->work('redis', '--concurrency=10', '--stop-when-empty');
        $this->until(fn(): bool => str_contains($worker->getOutput(), 'RUNNING'), $worker);
        while ($worker->isRunning()) {
            try {
                // resumes a worker that is not paused
                $worker->signal(SIGCONT);
            } catch (LogicException) {
                // it ended since it was asked whether it runs: how it did is checked below
                break;
            }
            usleep(1000);
        }

        self::assertSame(0, $worker->getExitCode(), $this->outputOf($worker));
        self::assertSame(range(1, 60), $this->numbers($this->done()), $this->outputOf($worker));
        self::assertSame([], $this->failed(), $this->outputOf($worker));
    }

    public function test_an_idle_worker_stops_at_once(): void
    {
        $worker = $this->work('redis', '--concurrency=5', '--sleep=30');
        usleep(2_000_000);
        self::assertTrue($worker->isRunning(), $this->outputOf($worker));

        $started = microtime(true);
        $worker->signal(SIGTERM);
        self::assertSame(0, $worker->wait(), $this->outputOf($worker));
        self::assertLessThan(3, microtime(true) - $started);
    }

    public function test_the_queue_is_not_empty_while_a_running_job_may_add_to_it(): void
    {
        $this->dispatch('redis', 3, 'dispatch', seconds: 0.5);

        $worker = $this->work('redis', '--concurrency=10', '--stop-when-empty', '--sleep=0.1');
        self::assertSame(0, $worker->wait(), $this->outputOf($worker));
        self::assertSame([1, 2, 3, 101, 102, 103], $this->numbers($this->done()));
    }

    public function test_max_jobs_is_not_exceeded(): void
    {
        $this->dispatch('redis', 9);

        $worker = $this->work('redis', '--concurrency=5', '--max-jobs=7');
        self::assertSame(0, $worker->wait(), $this->outputOf($worker));
        self::assertCount(7, $this->done());
        self::assertSame(2, $this->left('redis'));
    }

    public function test_once_runs_one_job(): void
    {
        $this->dispatch('redis', 3);

        $worker = $this->work('redis', '--once');
        self::assertSame(0, $worker->wait(), $this->outputOf($worker));
        self::assertSame([1], $this->numbers($this->done()));
    }

    public function test_a_blocking_pop_does_not_keep_the_running_jobs_waiting(): void
    {
        $this->dispatch('redis', 4);

        $started = microtime(true);
        $worker = $this->work('redis', '--concurrency=10', env: ['REDIS_QUEUE_BLOCK_FOR' => '5']);
        $this->until(fn(): bool => count($this->done()) === 4, $worker);
        self::assertLessThan(5, microtime(true) - $started);

        $worker->signal(SIGTERM);
        self::assertSame(0, $worker->wait(), $this->outputOf($worker));
    }

    #[TestWith(['sync', 'is a "sync" one'])]
    #[TestWith(['nothing', 'is not configured'])]
    public function test_other_queues_are_refused(string $connection, string $message): void
    {
        $worker = $this->work($connection);
        self::assertSame(1, $worker->wait());
        self::assertStringContainsString($message, (string) preg_replace('/\s+/', ' ', $worker->getOutput()));
    }

    public function test_predis_is_refused(): void
    {
        $worker = $this->work('redis', env: ['REDIS_CLIENT' => 'predis']);
        self::assertSame(1, $worker->wait());
        self::assertStringContainsString('needs phpredis', (string) preg_replace('/\s+/', ' ', $worker->getOutput()));
    }

    private function dispatch(string $connection, int $count, string $does = 'wait', int $from = 1, float $seconds = 0.2): void
    {
        $code = sprintf(
            'foreach (range(%d, %d) as $number) { App\Jobs\Probe::dispatch(%s, $number, %s, %F)->onConnection(%s); }',
            $from,
            $from + $count - 1,
            var_export($this->queue, true),
            var_export($does, true),
            $seconds,
            var_export($connection, true),
        );
        $process = new Process([PHP_BINARY, '-r', sprintf(
            'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); %s',
            $code,
        )], self::APP, $this->environment());
        $process->mustRun();
    }

    /**
     * @param string|array<string, string> ...$arguments the command's, and "env"
     */
    private function work(string $connection, string|array ...$arguments): Process
    {
        $env = (array) ($arguments['env'] ?? []);
        unset($arguments['env']);

        $worker = new Process(
            [PHP_BINARY, 'artisan', 'nitro:work', $connection, ...array_values($arguments)],
            self::APP,
            [...$this->environment(), ...$env],
            timeout: 40,
        );
        $worker->start();

        return $worker;
    }

    /**
     * @return array<string, string|false>
     */
    private function environment(): array
    {
        // a worker booted in this process by another test says it serves HTTP: not something to pass on
        return ['REDIS_QUEUE' => $this->queue, 'APP_RUNNING_IN_CONSOLE' => false];
    }

    /**
     * @return list<array<string, mixed>> what the jobs recorded
     */
    private function done(): array
    {
        return $this->recorded($this->queue);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function failed(): array
    {
        return $this->recorded($this->queue . ':failed');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recorded(string $list): array
    {
        return array_map(static fn(string $json): array => json_decode($json, true), $this->redis->lRange($list, 0, -1));
    }

    /**
     * @param list<array<string, mixed>> $jobs
     * @return list<int>
     */
    private function numbers(array $jobs): array
    {
        $numbers = array_column($jobs, 'number');
        sort($numbers);

        return $numbers;
    }

    /**
     * Jobs the queue still holds, waiting or reserved.
     */
    private function left(string $connection): int
    {
        if ($connection === 'database') {
            return (int) $this->database->query('select count(*) from jobs')->fetchColumn();
        }

        $name = 'queues:' . $this->queue;

        return $this->redis->lLen($name) + $this->redis->zCard($name . ':reserved') + $this->redis->zCard($name . ':delayed');
    }

    private function recordedAsFailed(): int
    {
        return (int) $this->database->query('select count(*) from failed_jobs')->fetchColumn();
    }

    /**
     * Laravel's worker ends itself with SIGKILL after a timeout, and so does this one.
     */
    private function killedItself(Process $worker): bool
    {
        try {
            $worker->wait();
        } catch (ProcessSignaledException $exception) {
            return $exception->getSignal() === SIGKILL;
        }

        return false;
    }

    private function until(callable $condition, Process $worker): void
    {
        for ($deadline = microtime(true) + 15; !$condition(); usleep(20_000)) {
            self::assertTrue($worker->isRunning() && microtime(true) < $deadline, $this->outputOf($worker));
        }
    }

    private function outputOf(Process $worker): string
    {
        return $worker->getOutput() . $worker->getErrorOutput();
    }
}
