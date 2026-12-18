<?php

declare(strict_types=1);

namespace Nitromethane\Console;

use Illuminate\Console\Command;
use Nitromethane\Coroutine\Engine;
use Nitromethane\Server\FileWatcher;
use Nitromethane\Server\ServerState;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Process\Process;

#[AsCommand(name: 'nitro:start')]
final class StartCommand extends Command
{
    use InteractsWithServer;

    protected $signature = 'nitro:start
        {--host= : The IP address the server binds to}
        {--port= : The port the server listens on}
        {--workers= : Worker processes, one per CPU core when 0}
        {--task-workers= : Task worker processes}
        {--max-requests= : Requests a worker serves before it is replaced}
        {--no-coroutines : Serve one request at a time per worker}
        {--watch : Reload the workers when the application\'s files change}
        {--poll=1 : Seconds between two looks for changed files, with --watch}';

    protected $description = 'Start the Nitromethane server';

    private ?Process $server = null;

    public function handle(): int
    {
        $engine = Engine::detect();
        if ($engine === null) {
            $this->components->error('Nitromethane needs the OpenSwoole (^26.11.1) or the Swoole (^6.3.0) PHP extension.');

            return self::FAILURE;
        }

        if (($pid = $this->serverPid()) !== null) {
            $this->components->error(sprintf('The server is already running (pid %d). Stop it with nitro:stop.', $pid));

            return self::FAILURE;
        }

        $config = (array) config('nitro', []);
        foreach (['host' => 'host', 'port' => 'port', 'workers' => 'workers', 'task-workers' => 'task_workers', 'max-requests' => 'max_requests'] as $option => $key) {
            if ($this->option($option) !== null) {
                $config[$key] = is_numeric($this->option($option)) ? (int) $this->option($option) : $this->option($option);
            }
        }

        if ($this->option('no-coroutines')) {
            $config['coroutines'] = false;
        }

        $stateFile = storage_path('logs/nitro-server-state.json');
        (new ServerState(base_path(), base_path('vendor/autoload.php'), $config))->write($stateFile);

        $this->server = new Process(
            [PHP_BINARY, realpath(__DIR__ . '/../../bin/nitro-server') ?: __DIR__ . '/../../bin/nitro-server', $stateFile],
            base_path(),
            null,
            null,
            null,
        );
        $this->server->start(function (string $type, string $output): void {
            $this->output->write($output);
        });

        $this->trap([SIGINT, SIGTERM], function (): void {
            $this->stopServer();
        });

        $watcher = $this->option('watch') ? new FileWatcher(base_path(), (array) ($config['watch'] ?? [])) : null;
        $poll = max(0.2, (float) $this->option('poll'));
        $lastLook = microtime(true);

        while ($this->server->isRunning()) {
            usleep(100_000);

            if ($watcher !== null && microtime(true) - $lastLook >= $poll) {
                $lastLook = microtime(true);
                $changed = $watcher->changed();

                if ($changed !== [] && ($pid = $this->serverPid()) !== null) {
                    $this->components->info(sprintf('%s changed: reloading the workers.', $changed[0]));
                    $this->signal($pid, SIGUSR1);
                }
            }
        }

        return $this->server->getExitCode() === 0 || $this->server->getExitCode() === null ? self::SUCCESS : self::FAILURE;
    }

    private function stopServer(): void
    {
        if ($this->server === null || !$this->server->isRunning()) {
            return;
        }

        $this->server->signal(SIGTERM);
        $this->server->wait();
    }
}
