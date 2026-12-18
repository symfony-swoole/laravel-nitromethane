<?php

declare(strict_types=1);

namespace Nitromethane\Concurrency;

use Carbon\CarbonInterval;
use Closure;
use Illuminate\Contracts\Concurrency\Driver;
use Illuminate\Support\Defer\DeferredCallback;
use Nitromethane\Coroutine\Co;

use function Illuminate\Support\defer;

/**
 * Laravel's Concurrency facade on coroutines: Concurrency::driver('coroutine')->run([...]) - or plain
 * Concurrency::run() where config/concurrency.php names it the default - runs the tasks in coroutines of the
 * current worker, which see the request, instead of in child processes that boot the application anew.
 */
final class CoroutineDriver implements Driver
{
    public function run(Closure|array $tasks, CarbonInterval|int|null $timeout = null): array
    {
        $tasks = $tasks instanceof Closure ? [$tasks] : $tasks;
        $seconds = match (true) {
            $timeout instanceof CarbonInterval => $timeout->totalSeconds,
            is_int($timeout) => (float) $timeout,
            default => null,
        };

        return Co::concurrent($tasks, $seconds);
    }

    public function defer(Closure|array $tasks): DeferredCallback
    {
        $tasks = $tasks instanceof Closure ? [$tasks] : $tasks;

        return defer(static function () use ($tasks): void {
            foreach ($tasks as $task) {
                Co::go($task);
            }
        });
    }
}
