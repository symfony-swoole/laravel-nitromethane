<?php

declare(strict_types=1);

namespace Nitromethane\Console;

use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'nitro:reload')]
final class ReloadCommand extends Command
{
    use InteractsWithServer;

    protected $signature = 'nitro:reload {--tasks : Reload only the task workers}';

    protected $description = 'Replace the server\'s workers: they finish their requests, and new ones load the code anew';

    public function handle(): int
    {
        $pid = $this->serverPid();
        if ($pid === null) {
            $this->components->error('The server is not running.');

            return self::FAILURE;
        }

        $this->signal($pid, $this->option('tasks') ? SIGUSR2 : SIGUSR1);
        $this->components->info('The workers are being reloaded.');

        return self::SUCCESS;
    }
}
