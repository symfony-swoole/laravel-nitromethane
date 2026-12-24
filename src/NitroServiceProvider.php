<?php

declare(strict_types=1);

namespace Nitromethane;

use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\ServiceProvider;
use Nitromethane\Cache\TableStore;
use Nitromethane\Console\InstallCommand;
use Nitromethane\Console\ReloadCommand;
use Nitromethane\Console\StartCommand;
use Nitromethane\Console\StatusCommand;
use Nitromethane\Console\StopCommand;
use Nitromethane\Console\WorkCommand;
use Nitromethane\Queue\CoroutineWorker;
use Nitromethane\Queue\TaskConnector;
use Nitromethane\Server\Tables;

final class NitroServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/nitro.php', 'nitro');

        $this->app->singleton(Nitro::class, fn($app) => new Nitro($app));
        $this->app->alias(Nitro::class, 'nitro');

        // no scope to reset between jobs, as Laravel's worker has: each job runs in one of its own
        $this->app->singleton(WorkCommand::class, static fn($app) => new WorkCommand(
            new CoroutineWorker($app['queue'], $app['events'], $app[ExceptionHandler::class], static fn() => $app->isDownForMaintenance()),
            $app['cache.store'],
        ));

        $this->app->afterResolving('queue', static function (QueueManager $queue, $app): void {
            $queue->addConnector('nitro', static fn() => new TaskConnector($app));
        });

        $this->app->afterResolving('cache', static function (CacheManager $cache): void {
            $cache->extend('nitro', function ($app, array $config) {
                /** @var CacheManager $this */
                return $this->repository(new TableStore(
                    Tables::get(Tables::CACHE),
                    (int) $app['config']->get('nitro.cache.bytes', 10000),
                ), $config);
            });
        });
    }

    public function boot(): void
    {
        if (!$this->app->runningInConsole()) {
            return;
        }

        $this->publishes([__DIR__ . '/../config/nitro.php' => config_path('nitro.php')], 'nitro-config');

        $this->commands([
            InstallCommand::class,
            StartCommand::class,
            StopCommand::class,
            ReloadCommand::class,
            StatusCommand::class,
            WorkCommand::class,
        ]);
    }
}
