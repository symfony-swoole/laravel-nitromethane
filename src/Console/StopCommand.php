<?php

declare(strict_types=1);

namespace Nitromethane\Console;

use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'nitro:stop')]
final class StopCommand extends Command
{
    use InteractsWithServer;

    protected $signature = 'nitro:stop {--wait=35 : Seconds to wait for the workers to finish their requests}';

    protected $description = 'Stop the Nitromethane server';

    public function handle(): int
    {
        $pid = $this->serverPid();
        if ($pid === null) {
            $this->components->info('The server is not running.');

            return self::SUCCESS;
        }

        $this->signal($pid, SIGTERM);
        $deadline = microtime(true) + (float) $this->option('wait');
        while ($this->isRunning($pid) && microtime(true) < $deadline) {
            usleep(100_000);
        }

        if ($this->isRunning($pid)) {
            $this->components->error(sprintf('The server (pid %d) is still running.', $pid));

            return self::FAILURE;
        }

        @unlink($this->pidFile());
        $this->components->info('The server stopped.');

        return self::SUCCESS;
    }
}
