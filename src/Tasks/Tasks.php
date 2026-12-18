<?php

declare(strict_types=1);

namespace Nitromethane\Tasks;

use Closure;
use Illuminate\Contracts\Container\Container;
use Nitromethane\Coroutine\Co;
use Swoole\Http\Server;

/**
 * Work handed to the server's task workers: other processes of the same server, with the application booted.
 *
 * Without task workers (or outside the server) the work runs in the current process: dispatch() in a coroutine of
 * its own, run() concurrently in coroutines.
 */
final class Tasks
{
    public function __construct(private readonly Container $app) {}

    /**
     * Hands the task to a task worker and returns at once.
     */
    public function dispatch(Closure|object $task): bool
    {
        $server = $this->server();
        if ($server === null || (int) ($server->setting['task_worker_num'] ?? 0) === 0) {
            Co::go(fn() => TaskPayload::wrap($task)->run($this->app));

            return true;
        }

        return $server->task(TaskPayload::wrap($task)) !== false;
    }

    /**
     * Runs the tasks in task workers, concurrently, and returns their results under the tasks' keys.
     *
     * @param array<array-key, Closure|object> $tasks
     * @return array<array-key, mixed>
     */
    public function run(array $tasks, float $timeout = 10.0): array
    {
        $server = $this->server();
        if ($server === null || (int) ($server->setting['task_worker_num'] ?? 0) === 0) {
            return Co::concurrent(array_map(
                fn(Closure|object $task): Closure => fn() => TaskPayload::wrap($task)->run($this->app),
                $tasks,
            ), $timeout);
        }

        $keys = array_keys($tasks);
        $results = $server->taskCo(array_values(array_map(TaskPayload::wrap(...), $tasks)), $timeout);

        $named = [];
        foreach ($keys as $index => $key) {
            $result = $results[$index] ?? false;
            if ($result instanceof TaskFailure) {
                throw TaskFailed::from($result);
            }

            if ($result === false) {
                throw TaskFailed::timedOut($timeout);
            }

            $named[$key] = $result;
        }

        return $named;
    }

    private function server(): ?Server
    {
        return $this->app->bound('nitro.server') ? $this->app->make('nitro.server') : null;
    }
}
