<?php

declare(strict_types=1);

namespace Nitromethane\Console;

use Illuminate\Console\Command;
use Nitromethane\Coroutine\Engine;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'nitro:status')]
final class StatusCommand extends Command
{
    use InteractsWithServer;

    protected $signature = 'nitro:status';

    protected $description = 'Whether the Nitromethane server is running';

    public function handle(): int
    {
        $engine = Engine::detect();
        $this->components->twoColumnDetail('Engine', $engine !== null ? $engine->label() . ' ' . $engine->version() : '<fg=red>none</>');

        $pid = $this->serverPid();
        $this->components->twoColumnDetail('Server', $pid !== null ? sprintf('<fg=green>running</> (pid %d)', $pid) : 'not running');

        return $pid !== null ? self::SUCCESS : self::FAILURE;
    }
}
