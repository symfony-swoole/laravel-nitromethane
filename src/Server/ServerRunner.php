<?php

declare(strict_types=1);

namespace Nitromethane\Server;

use Nitromethane\Coroutine\Context;
use Nitromethane\Coroutine\Engine;
use Nitromethane\Events\TaskReceived;
use Nitromethane\Events\WorkerStarting;
use Nitromethane\Events\WorkerStopping;
use Nitromethane\Http\AccessLog;
use Nitromethane\Http\RequestFactory;
use Nitromethane\Http\ResponseEmitter;
use Nitromethane\Http\StaticFiles;
use Nitromethane\HttpClient\KeptConnections;
use Nitromethane\Tasks\TaskPayload;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Http\Server;
use Swoole\Server\Task;
use Throwable;

/**
 * The server process: the master, the manager, and each worker, which boots the application once and serves request
 * after request.
 */
final class ServerRunner
{
    private ?Worker $worker = null;

    private ?RequestHandler $handler = null;

    public function __construct(private readonly ServerState $state) {}

    public function run(): void
    {
        $engine = Engine::require();
        $state = $this->state;
        $https = (bool) $state->get('https', false);

        $server = new Server(
            (string) $state->get('host', '127.0.0.1'),
            (int) $state->get('port', 8000),
            strtolower((string) $state->get('mode', 'process')) === 'base' ? SWOOLE_BASE : SWOOLE_PROCESS,
            $https ? SWOOLE_SOCK_TCP | SWOOLE_SSL : SWOOLE_SOCK_TCP,
        );

        $server->set($this->settings($engine));
        Tables::create((array) $state->get('tables', []), (array) $state->get('cache', []));

        $server->on('start', function (Server $server) use ($engine): void {
            $this->title('master');
            fwrite(STDERR, sprintf(
                "Nitromethane serving on http%s://%s:%d with %s %s, %d workers%s.\n",
                $this->state->get('https') ? 's' : '',
                $this->state->get('host'),
                $this->state->get('port'),
                $engine->label(),
                $engine->version(),
                $server->setting['worker_num'] ?? 0,
                ($server->setting['task_worker_num'] ?? 0) > 0
                    ? sprintf(' and %d task workers', $server->setting['task_worker_num'])
                    : '',
            ));
        });
        $server->on('managerStart', fn() => $this->title('manager'));
        $server->on('workerStart', $this->workerStart(...));
        $server->on('workerStop', $this->workerStop(...));
        $server->on('workerError', static function (Server $server, int $workerId, int $pid, int $exitCode, int $signal): void {
            fwrite(STDERR, sprintf("Worker %d (pid %d) exited with code %d, signal %d.\n", $workerId, $pid, $exitCode, $signal));
        });
        $server->on('request', function (SwooleRequest $request, SwooleResponse $response): void {
            $this->handler?->handle($request, $response);
        });
        $server->on('task', $this->task(...));
        $server->on('finish', static fn() => null);
        $server->on('shutdown', function (): void {
            $pidFile = (string) $this->state->get('pid_file', '');
            if ($pidFile !== '' && is_file($pidFile)) {
                @unlink($pidFile);
            }
        });

        $server->start();
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(Engine $engine): array
    {
        $state = $this->state;
        $coroutines = (bool) $state->get('coroutines', true);
        $workers = (int) $state->get('workers', 0);

        $settings = [
            'worker_num' => $workers > 0 ? $workers : max(1, function_exists('swoole_cpu_num') ? swoole_cpu_num() : 1),
            'task_worker_num' => max(0, (int) $state->get('task_workers', 0)),
            'task_enable_coroutine' => $coroutines,
            'max_request' => max(0, (int) $state->get('max_requests', 10000)),
            'max_wait_time' => max(1, (int) $state->get('max_wait_time', 30)),
            'reload_async' => true,
            'enable_coroutine' => $coroutines,
            'hook_flags' => $coroutines ? ($state->get('hook_flags') ?? $engine->allHooks()) : 0,
            'max_coroutine' => max(100, (int) $state->get('max_coroutines', 100000)),
            'package_max_length' => 10 * 1024 * 1024,
            'buffer_output_size' => 10 * 1024 * 1024,
            'send_yield' => true,
            'http_compression' => true,
            'enable_static_handler' => false,
            'pid_file' => (string) $state->get('pid_file'),
        ];

        $logFile = (string) $state->get('log_file', '');
        if ($logFile !== '') {
            $settings['log_file'] = $logFile;
        }

        return [...$settings, ...(array) $state->get('settings', [])];
    }

    private function workerStart(Server $server, int $workerId): void
    {
        $taskWorker = (bool) $server->taskworker;
        $this->title($taskWorker ? 'task worker ' . $workerId : 'worker ' . $workerId);

        try {
            $this->worker = Worker::boot($this->state->basePath, $this->state->config, static function ($app) use ($server): void {
                $app->instance(Server::class, $server);
                $app->instance('nitro.server', $server);
            });
        } catch (Throwable $exception) {
            fwrite(STDERR, sprintf("Worker %d could not boot the application: %s\n", $workerId, $exception));
            // the manager starts it again; wait a little so a broken application does not spin
            sleep(1);
            $server->stop($workerId);

            return;
        }

        $app = $this->worker->app;
        foreach ($this->worker->warnings as $warning) {
            fwrite(STDERR, "[nitromethane] {$warning}\n");
        }

        if (!$taskWorker) {
            $static = (array) $this->state->get('static_files', []);
            $accessLog = (array) $this->state->get('access_log', []);
            $requests = new RequestFactory([
                'SERVER_PORT' => (int) $this->state->get('port', 8000),
                'HTTPS' => $this->state->get('https') ? 'on' : 'off',
                'DOCUMENT_ROOT' => (string) ($static['root'] ?? $this->state->basePath . '/public'),
            ]);

            $this->handler = new RequestHandler(
                $this->worker,
                $requests,
                new ResponseEmitter(compression: (bool) ($server->setting['http_compression'] ?? false)),
                ($static['enabled'] ?? true)
                    ? new StaticFiles(
                        (string) ($static['root'] ?? $this->state->basePath . '/public'),
                        (array) ($static['mime_types'] ?? []),
                        (array) ($static['headers'] ?? []),
                    )
                    : null,
                ($accessLog['enabled'] ?? false) ? new AccessLog((string) ($accessLog['format'] ?? '%h "%r" %>s %b %Dus')) : null,
                (bool) $this->state->get('coroutines', true) ? (int) $this->state->get('max_concurrent_requests', 64) : 0,
            );

            if ($workerId === 0) {
                Ticks::start($app);
            }
        }

        $app['events']->dispatch(new WorkerStarting($app, $workerId, $taskWorker));
    }

    private function workerStop(Server $server, int $workerId): void
    {
        if ($this->worker === null) {
            return;
        }

        Ticks::stop();

        try {
            $this->worker->app['events']->dispatch(new WorkerStopping($this->worker->app, $workerId));
        } catch (Throwable $exception) {
            $this->worker->report($exception);
        }

        KeptConnections::close();
    }

    /**
     * A task, run in a scope of its own. With coroutines, the server passes a Task; without, the task's id, the
     * worker that sent it and its data.
     */
    private function task(Server $server, mixed ...$arguments): mixed
    {
        $task = $arguments[0] ?? null;
        $data = $task instanceof Task ? $task->data : ($arguments[2] ?? null);

        if ($this->worker === null) {
            return null;
        }

        $result = Context::run(fn() => Lifecycle::run(
            Lifecycle::KIND_TASK,
            $data instanceof TaskPayload ? $data->name() : get_debug_type($data),
            function () use ($data): mixed {
                $app = $this->worker->app;
                $app['events']->dispatch(new TaskReceived($app, $data));

                try {
                    return $data instanceof TaskPayload ? $data->run($app) : null;
                } catch (Throwable $exception) {
                    $this->worker->report($exception);

                    return TaskPayload::failure($exception);
                }
            },
        ), kind: 'task');

        if ($task instanceof Task) {
            $task->finish($result);

            return null;
        }

        return $result;
    }

    private function title(string $role): void
    {
        if (function_exists('cli_set_process_title') && PHP_OS_FAMILY === 'Linux') {
            @cli_set_process_title(sprintf('nitromethane: %s (%s)', $role, $this->state->basePath));
        }
    }
}
