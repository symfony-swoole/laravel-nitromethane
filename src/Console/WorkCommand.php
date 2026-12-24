<?php

declare(strict_types=1);

namespace Nitromethane\Console;

use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Console\WorkCommand as LaravelWorkCommand;
use Nitromethane\Coroutine\Engine;
use Nitromethane\Queue\CoroutineWorker;
use Nitromethane\Queue\WorkerProcess;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use WeakMap;

/**
 * queue:work with --concurrency: one process that handles many jobs at once, each in a coroutine.
 *
 * artisan has booted the application by the time the command runs, too late to make its services coroutine-safe. So
 * the command replaces its process with bin/nitro-worker, which boots the application anew as the server's workers
 * do, and runs this same command there.
 */
#[AsCommand(name: 'nitro:work')]
final class WorkCommand extends LaravelWorkCommand
{
    protected $signature = 'nitro:work
        {connection? : The name of the queue connection to work}
        {--concurrency= : Jobs handled at once, each in a coroutine; nitro.queue.concurrency by default}
        {--name=default : The name of the worker}
        {--queue= : The names of the queues to work}
        {--once : Only process the next job on the queue}
        {--stop-when-empty : Stop when the queue is empty}
        {--delay=0 : The number of seconds to delay failed jobs (Deprecated)}
        {--stop-when-empty-for=0 : Stop when no jobs have been processed for the given number of seconds}
        {--backoff=0 : The number of seconds to wait before retrying a job that encountered an uncaught exception}
        {--max-jobs=0 : The number of jobs to process before stopping}
        {--max-time=0 : The maximum number of seconds the worker should run}
        {--force : Force the worker to run even in maintenance mode}
        {--memory=128 : The memory limit in megabytes, of the process with all its jobs}
        {--sleep=3 : The number of seconds to sleep when no job is available}
        {--rest=0 : The number of seconds to rest after a job before its place is taken by another}
        {--timeout=60 : The number of seconds a job can run}
        {--tries=1 : The number of times to attempt a job before logging it failed}
        {--json : Output the queue worker information as JSON}';

    protected $description = 'Process jobs on the queue, many at once in one process';

    /**
     * When each running job was started.
     *
     * @var WeakMap<Job, float>|null
     */
    private ?WeakMap $startedAt = null;

    public function handle()
    {
        if (Engine::detect() === null) {
            $this->components->error('Nitromethane needs the OpenSwoole (^26.11.1) or the Swoole (^6.3.0) PHP extension.');

            return self::FAILURE;
        }

        $connection = (string) ($this->argument('connection') ?: $this->laravel['config']['queue.default']);
        if (($problem = WorkerProcess::problemWith($this->laravel['config'], $connection)) !== null) {
            $this->components->error($problem);

            return self::FAILURE;
        }

        if ($this->concurrency() < 1) {
            $this->components->error('--concurrency must be 1 or more.');

            return self::FAILURE;
        }

        if (!WorkerProcess::isRunning()) {
            if (!function_exists('pcntl_exec')) {
                $this->components->error('nitro:work needs the pcntl PHP extension.');

                return self::FAILURE;
            }

            WorkerProcess::replaceThisOne($this->laravel->basePath(), $this->input);
        }

        $this->startedAt = new WeakMap();
        if ($this->worker instanceof CoroutineWorker) {
            $this->worker->setConcurrency($this->concurrency());
        }

        return WorkerProcess::runInCoroutines(
            (array) $this->laravel['config']->get('nitro', []),
            $this->concurrency(),
            fn(): mixed => parent::handle(),
        );
    }

    private function concurrency(): int
    {
        return (int) ($this->option('concurrency') ?? $this->laravel['config']->get('nitro.queue.concurrency', 10));
    }

    /**
     * Laravel's line about a job, with the job's own start, and written whole: the jobs' lines are written in turn.
     */
    protected function writeOutput(Job $job, $status, ?Throwable $exception = null)
    {
        $output = $this->output;
        $buffer = new BufferedOutput($output->getVerbosity(), $output->isDecorated(), $output->getFormatter());

        $this->output = new OutputStyle($this->input, $buffer);
        $this->latestStartedAt = $this->startedAt[$job] ?? microtime(true);

        try {
            parent::writeOutput($job, $status, $exception);
            if ($status === 'starting' && $this->startedAt !== null) {
                $this->startedAt[$job] = microtime(true);
            }
        } finally {
            $this->output = $output;
        }

        $output->write($buffer->fetch(), false, OutputInterface::OUTPUT_RAW);
    }
}
