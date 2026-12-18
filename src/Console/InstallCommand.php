<?php

declare(strict_types=1);

namespace Nitromethane\Console;

use Illuminate\Console\Command;
use Nitromethane\Coroutine\Engine;
use Nitromethane\Foundation\Application;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'nitro:install')]
final class InstallCommand extends Command
{
    protected $signature = 'nitro:install';

    protected $description = 'Publish config/nitro.php and make bootstrap/app.php use Nitromethane\'s application';

    public function handle(): int
    {
        $this->callSilently('vendor:publish', ['--tag' => 'nitro-config']);
        $this->components->info('config/nitro.php is published.');

        $bootstrap = base_path('bootstrap/app.php');
        $code = is_file($bootstrap) ? (string) file_get_contents($bootstrap) : '';

        if (str_contains($code, Application::class)) {
            $this->components->info('bootstrap/app.php already uses ' . Application::class . '.');
        } elseif (str_contains($code, 'use Illuminate\Foundation\Application;')) {
            file_put_contents($bootstrap, str_replace(
                'use Illuminate\Foundation\Application;',
                'use ' . Application::class . ';',
                $code,
            ));
            $this->components->info('bootstrap/app.php now uses ' . Application::class . '.');
        } else {
            $this->components->warn(
                'bootstrap/app.php does not import Illuminate\Foundation\Application. Make it create a '
                . Application::class . ' (or a subclass of it) yourself.',
            );
        }

        $engine = Engine::detect();
        if ($engine === null) {
            $this->components->warn('Neither OpenSwoole nor Swoole is loaded: install one of them before nitro:start.');
        } else {
            $this->components->info(sprintf('%s %s is loaded. Start the server with php artisan nitro:start.', $engine->label(), $engine->version()));
        }

        return self::SUCCESS;
    }
}
