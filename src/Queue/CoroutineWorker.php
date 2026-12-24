<?php

declare(strict_types=1);

namespace Nitromethane\Queue;

use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\WorkerIdle;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Queue\WorkerStopReason;
use Nitromethane\Coroutine\Context;
use Nitromethane\Coroutine\Engine;
use Nitromethane\Server\Lifecycle;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Process;
use Swoole\Timer;
use Throwable;

/**
 * Laravel's queue worker, handling up to $concurrency jobs at once in one process: nitro:work.
 *
 * One coroutine takes jobs off the queue. Each job runs in a coroutine and a scope of its own, as a request does in
 * the server, with its own database and Redis connections from the worker's pools. A job is taken only once there is
 * a free place for it, so none is reserved before it can start.
 *
 * What a job goes through - its events, attempts, backoff, failure - is Laravel's own code (Worker::process()). Only
 * the loop around it is replaced. Whatever makes Laravel's worker stop makes this one stop taking jobs; it stops once
 * those it runs are done.
 */
final class CoroutineWorker extends Worker
{
    /**
     * Seconds the worker waits at most before it looks again whether it should stop.
     */
    private const float SLICE = 0.25;

    private const array SIGNALS = [SIGQUIT, SIGTERM, SIGINT, SIGUSR2, SIGCONT];

    /**
     * Not in Laravel 12's worker.
     */
    protected $jobsProcessed = 0;

    protected $lastJobProcessedAt;

    public $currentJob = null;

    private int $concurrency = 1;

    /**
     * The jobs being run, by a number of their own, each with the seconds it may take (0: as long as it likes).
     *
     * @var array<int, array{job: \Illuminate\Contracts\Queue\Job, timeout: int}>
     */
    private array $running = [];

    private int $sequence = 0;

    private bool $timedOut = false;

    public function setConcurrency(int $concurrency): self
    {
        $this->concurrency = max(1, $concurrency);

        return $this;
    }

    public function daemon($connectionName, $queue, WorkerOptions $options)
    {
        if ($this->supportsAsyncSignals()) {
            $this->listenForSignals($connectionName, $queue, $options);
            $this->handleSignalsBetweenCoroutines();
        }

        $this->raiseWorkerStartingEvent($connectionName, $queue, $options);
        $watchdog = $this->watchForABlockedProcess($connectionName, $queue, $options);

        try {
            [$status, $reason] = $this->consume($connectionName, $queue, $options);

            while ($this->running !== []) {
                Engine::require()->sleep(0.02);
            }
        } finally {
            $this->stopWatching($watchdog);
        }

        if ($this->timedOut) {
            // the coroutine of the job that timed out still waits for something: only the end of the process ends it
            $this->kill(self::$timedOutExitCode ?? self::EXIT_ERROR, $options, WorkerStopReason::TimedOut, $connectionName, $queue);
        }

        if ($this->supportsAsyncSignals()) {
            $this->stopHandlingSignals();
        }

        return $this->stop($status, $options, $reason, $connectionName, $queue);
    }

    public function runNextJob($connectionName, $queue, WorkerOptions $options)
    {
        $job = $this->takeJob($connectionName, $queue);

        if ($job === null) {
            $this->sleep($options->sleep);

            return null;
        }

        $slots = new Channel(1);
        $slots->push(true);
        $watchdog = $this->watchForABlockedProcess($connectionName, $queue, $options);

        try {
            $this->start($job, $connectionName, $options, $slots);

            while ($this->running !== []) {
                Engine::require()->sleep(0.02);
            }
        } finally {
            $this->stopWatching($watchdog);
        }

        if ($this->timedOut) {
            $this->kill(self::$timedOutExitCode ?? self::EXIT_ERROR, $options, WorkerStopReason::TimedOut, $connectionName, $queue);
        }

        return null;
    }

    /**
     * Takes jobs and starts them until something says to stop.
     *
     * @return array{int, WorkerStopReason}
     */
    private function consume(string $connectionName, string $queue, WorkerOptions $options): array
    {
        $slots = new Channel($this->concurrency);
        $lastRestart = $this->getTimestampOfLastQueueRestart();
        $startTime = $this->currentTime();
        $idle = false;

        for ($first = true; ; $first = false) {
            // all places taken: wait for one, but notice a signal or a job that timed out
            while ($slots->push(true, self::SLICE) === false && !$this->interrupted()) {
            }

            if (!$first || $this->interrupted()) {
                $stop = $this->reasonToStop($options, $lastRestart, $startTime, $idle);
                if ($stop !== null) {
                    return $stop;
                }
            }

            if (!Context::run(fn(): bool => $this->daemonShouldRun($options, $connectionName, $queue), kind: 'worker')) {
                $slots->pop();
                $idle = $this->running === [];
                $this->pause($options->sleep > 0 ? (float) $options->sleep : 1.0, $options);

                continue;
            }

            // a job still running may add another one: the queue is empty only if none was as it was looked at
            $alone = $this->running === [];
            $job = $this->takeJob($connectionName, $queue);
            $idle = $job === null && $alone;

            if ($job === null) {
                $slots->pop();
                if (class_exists(WorkerIdle::class)) {
                    $this->events->dispatch(new WorkerIdle($connectionName, $queue, $options));
                }
                $this->pause((float) $options->sleep, $options);

                continue;
            }

            $this->jobsProcessed++;
            $this->start($job, $connectionName, $options, $slots);
        }
    }

    /**
     * Each look at the queue has a scope of its own, so what it resolved and the connections it used are let go of.
     */
    private function takeJob(string $connectionName, string $queue): mixed
    {
        return Context::run(
            fn(): mixed => $this->getNextJob($this->manager->connection($connectionName), $queue),
            kind: 'worker',
        );
    }

    /**
     * Runs the job in a coroutine of its own, and gives its place to another one when it is done.
     */
    private function start(mixed $job, string $connectionName, WorkerOptions $options, Channel $slots): void
    {
        $id = ++$this->sequence;
        $timeout = max(0, (int) $this->timeoutForJob($job, $options));
        $this->running[$id] = ['job' => $job, 'timeout' => $timeout];
        if ($this->supportsAsyncSignals()) {
            $this->putOffTheAlarm();
        }

        Coroutine::create(function () use ($id, $job, $connectionName, $options, $slots, $timeout): void {
            $timer = $timeout > 0
                ? Timer::after($timeout * 1000, fn() => $this->timeOut($id, $options))
                : null;

            try {
                Context::run(
                    fn(): mixed => Lifecycle::run(
                        Lifecycle::KIND_MESSAGE,
                        $job->resolveName(),
                        fn(): mixed => $this->runJob($job, $connectionName, $options),
                    ),
                    kind: 'message',
                );
            } catch (Throwable $exception) {
                $this->exceptions->report($exception);
            } finally {
                if (is_int($timer)) {
                    Timer::clear($timer);
                }
                unset($this->running[$id]);
                $this->lastJobProcessedAt = $this->currentTime();
            }

            if ($options->rest > 0) {
                Engine::require()->sleep((float) $options->rest);
            }

            $slots->pop();
        });
    }

    /**
     * A job took longer than it may. Laravel's worker kills its process at once, which here would take the other jobs
     * with it: this one takes no more jobs, lets the others finish - each within its own time - and then does the same.
     */
    private function timeOut(int $id, WorkerOptions $options): void
    {
        $job = $this->running[$id]['job'] ?? null;
        if ($job === null) {
            return;
        }

        $this->timedOut = true;

        Coroutine::create(function () use ($id, $job, $options): void {
            try {
                Context::run(function () use ($job, $options): void {
                    $exception = $this->timeoutExceededException($job);
                    $connectionName = $job->getConnectionName();

                    $this->markJobAsFailedIfWillExceedMaxAttempts($connectionName, $job, (int) $options->maxTries, $exception);
                    $this->markJobAsFailedIfWillExceedMaxExceptions($connectionName, $job, $exception);
                    $this->markJobAsFailedIfItShouldFailOnTimeout($connectionName, $job, $exception);

                    $this->events->dispatch(new JobTimedOut($connectionName, $job, $this->timeoutForJob($job, $options)));
                }, kind: 'message');
            } catch (Throwable $exception) {
                $this->exceptions->report($exception);
            } finally {
                unset($this->running[$id]);
            }
        });
    }

    /**
     * Has the engine deliver the signals, from its event loop and so between coroutines. A handler PHP runs itself
     * interrupts a coroutine in the middle of anything - loading a class, reading a coroutine-local property - and
     * others then find that class or property missing.
     */
    private function handleSignalsBetweenCoroutines(): void
    {
        foreach (self::SIGNALS as $signal) {
            $handler = pcntl_signal_get_handler($signal);
            if (!is_callable($handler)) {
                continue;
            }

            pcntl_signal($signal, SIG_DFL);
            Process::signal($signal, function () use ($signal, $handler): void {
                $this->shouldQuit = $this->shouldQuit || in_array($signal, [SIGQUIT, SIGTERM, SIGINT], true);
                Coroutine::create(function () use ($signal, $handler): void {
                    try {
                        Context::run(static fn(): mixed => $handler($signal), kind: 'worker');
                    } catch (Throwable $exception) {
                        $this->exceptions->report($exception);
                    }
                });
            });
        }
    }

    private function stopHandlingSignals(): void
    {
        foreach (self::SIGNALS as $signal) {
            Process::signal($signal, null);
        }
    }

    /**
     * Timers run only while the process waits. A job that computes for longer than any running job may take keeps them
     * from running, and all other jobs with them: an alarm, put off once a second, ends the process then.
     */
    private function watchForABlockedProcess(string $connectionName, string $queue, WorkerOptions $options): ?int
    {
        if (!$this->supportsAsyncSignals()) {
            return null;
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, function () use ($connectionName, $queue, $options): void {
            try {
                $this->exceptions->report(new RuntimeException(sprintf(
                    'A job kept the worker from running anything else for longer than its jobs may take. Those it was running: %s.',
                    implode(', ', array_map(static fn(array $running): string => $running['job']->resolveName(), $this->running)),
                )));
                $this->kill(self::$timedOutExitCode ?? self::EXIT_ERROR, $options, WorkerStopReason::TimedOut, $connectionName, $queue);
            } finally {
                // whatever the interrupted job was in the middle of, the process ends here
                posix_kill(getmypid(), SIGKILL);
            }
        });

        $timer = Timer::tick(1000, $this->putOffTheAlarm(...));

        return is_int($timer) ? $timer : null;
    }

    private function putOffTheAlarm(): void
    {
        $timeouts = array_column($this->running, 'timeout');
        pcntl_alarm($timeouts === [] || in_array(0, $timeouts, true) ? 0 : max($timeouts) + 2);
    }

    private function stopWatching(?int $timer): void
    {
        if ($timer !== null) {
            Timer::clear($timer);
            pcntl_alarm(0);
        }
    }

    /**
     * @return array{int, WorkerStopReason}|null
     */
    private function reasonToStop(WorkerOptions $options, mixed $lastRestart, float $startTime, bool $empty): ?array
    {
        return match (true) {
            $this->timedOut => [self::$timedOutExitCode ?? self::EXIT_ERROR, WorkerStopReason::TimedOut],
            $this->lostConnection => [self::EXIT_SUCCESS, WorkerStopReason::LostConnection],
            $this->shouldQuit => [self::EXIT_SUCCESS, WorkerStopReason::Interrupted],
            $this->memoryExceeded($options->memory) => [self::$memoryExceededExitCode ?? self::EXIT_MEMORY_LIMIT, WorkerStopReason::MaxMemoryExceeded],
            Context::run(fn(): bool => $this->queueShouldRestart($lastRestart), kind: 'worker') => [self::EXIT_SUCCESS, WorkerStopReason::ReceivedRestartSignal],
            $options->stopWhenEmpty && $empty => [self::EXIT_SUCCESS, WorkerStopReason::QueueEmpty],
            $options->stopWhenEmptyFor && $empty
                && $this->currentTime() - ($this->lastJobProcessedAt ?? $startTime) >= $options->stopWhenEmptyFor => [self::EXIT_SUCCESS, WorkerStopReason::QueueEmptyFor],
            $options->maxTime && $this->currentTime() - $startTime >= $options->maxTime => [self::EXIT_SUCCESS, WorkerStopReason::MaxTimeExceeded],
            $options->maxJobs && $this->jobsProcessed >= $options->maxJobs => [self::EXIT_SUCCESS, WorkerStopReason::MaxJobsExceeded],
            default => null,
        };
    }

    private function interrupted(): bool
    {
        return $this->shouldQuit || $this->timedOut || $this->lostConnection;
    }

    /**
     * Waits for the queue to have something, unless there is a reason to stop first.
     */
    private function pause(float $seconds, WorkerOptions $options): void
    {
        $until = microtime(true) + $seconds;

        do {
            Engine::require()->sleep(max(0.0, min(self::SLICE, $until - microtime(true))));
        } while (microtime(true) < $until && !$this->interrupted() && !($options->stopWhenEmpty && $this->running === []));
    }

    /**
     * Tells every running job that wants to know (Interruptible, Laravel 13) of the signal, not only the last one.
     */
    protected function notifyJobOfSignal(int $signal): void
    {
        if (!method_exists(parent::class, 'notifyJobOfSignal')) {
            return;
        }

        foreach ($this->running as $running) {
            $this->currentJob = $running['job'];
            parent::notifyJobOfSignal($signal);
        }

        $this->currentJob = null;
    }

    public function sleep($seconds)
    {
        Engine::require()->sleep((float) $seconds);
    }
}
