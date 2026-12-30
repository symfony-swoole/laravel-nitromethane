<?php

declare(strict_types=1);

namespace Nitromethane\Runtime;

use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Nitromethane\Concurrency\CoroutineDriver;
use Nitromethane\Database\ConnectionResolvers;
use Nitromethane\Foundation\Application;
use Nitromethane\HttpClient\KeptConnections;
use Nitromethane\Integrations\Integration;
use Nitromethane\Integrations\Integrations;
use Nitromethane\Pool\Pools;
use Nitromethane\Pool\SharedClients;
use Nitromethane\Runtime\Exception\NotACoroutineApplication;
use Nitromethane\State\CoroutineLocal;
use Nitromethane\State\FacadeInstanceCache;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Throwable;

/**
 * Prepares a Laravel application to serve many requests at once in one worker.
 *
 * install() runs on the application bootstrap/app.php returns, before its kernel bootstraps it: it registers how
 * the shared services are made coroutine-safe, which happens as the container builds them. seal() runs once the
 * kernel has bootstrapped it: it resolves the deferred providers and the warmed services into the shared base,
 * forgets what belongs to a single request, and hands facades a cache that keeps per-request roots apart.
 *
 * Both are what the server's worker does as it starts; a test can do the same to run requests concurrently in
 * process (Testing\ConcurrentRequests).
 */
final class CoroutineRuntime
{
    /**
     * @var list<string> what install() and seal() could not make coroutine-safe, for the worker to log
     */
    private array $warnings = [];

    /**
     * @var array<class-string<Integration>, Integration>
     */
    private array $integrations = [];

    /**
     * @param array{
     *     state?: array{services?: array<string, array<string, mixed>>, flush?: list<string>, warm?: list<string>},
     *     sandbox?: string,
     *     shared_in_isolation?: list<string>,
     *     pools?: array{defaults?: array<string, mixed>, connections?: array<string, array<string, mixed>>},
     *     concurrency_driver?: bool,
     * } $config what config/nitro.php says; read from the application's config once it has loaded, when empty
     */
    public function __construct(private array $config = []) {}

    public static function ensureCoroutineApplication(Container $app): Application
    {
        if (!$app instanceof Application) {
            throw NotACoroutineApplication::given($app);
        }

        return $app;
    }

    public function install(Container $app): void
    {
        $app = self::ensureCoroutineApplication($app);

        // each service is made coroutine-safe as the container builds it: before the kernel, the router or the
        // event dispatcher exist
        $this->upgradeServices($app, $this->services());
        $this->integrate($app);

        foreach (ConnectionResolvers::register() as $driver) {
            $this->warnings[] = sprintf(
                'The application resolves "%s" database connections itself: every request of a worker shares one PDO.',
                $driver,
            );
        }

        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
            $config = $app['config'];
            if ($config instanceof ConfigRepository) {
                // the configuration is read by every request; config([...]) and App::setLocale() write it
                $app->instance('config', CoroutineLocal::upgrade($config, ['items']));
            }

            // what config/nitro.php adds, before the service providers register
            if ($this->config === []) {
                $this->config = (array) $app['config']->get('nitro', []);
                $this->upgradeServices($app, array_diff_key($this->services(), CoroutineState::services()));
                $this->integrate($app);
            }
        });
    }

    /**
     * The integrations of the packages installed: what Nitromethane ships and config/nitro.php adds.
     *
     * @return list<Integration>
     */
    public function integrations(): array
    {
        return array_values($this->integrations);
    }

    /**
     * "Class::property" changes the leak detector leaves alone, as the integrations declare them.
     *
     * @return list<string>
     */
    public function sharedByDesign(): array
    {
        return array_merge([], ...array_map(
            static fn(Integration $integration): array => $integration->sharedByDesign(),
            array_values($this->integrations),
        ));
    }

    private function integrate(Application $app): void
    {
        $integrations = Integrations::resolve(
            array_values((array) ($this->config['integrations'] ?? [])),
            array_values((array) ($this->config['disabled_integrations'] ?? [])),
        );

        foreach ($integrations as $integration) {
            if (isset($this->integrations[$integration::class])) {
                continue;
            }

            $this->integrations[$integration::class] = $integration;
            $this->upgradeServices($app, $integration->services());
            $integration->install($app);
        }
    }

    /**
     * @param array<string, array<string, mixed>> $services
     */
    private function upgradeServices(Application $app, array $services): void
    {
        foreach ($services as $abstract => $definition) {
            if ($app->resolved($abstract)) {
                $this->warnings[] = sprintf(
                    '"%s" was resolved before the server could make it coroutine-safe; requests share its state.',
                    $abstract,
                );

                continue;
            }

            $app->extend($abstract, static fn(object $service): object => CoroutineLocal::upgrade(
                $service,
                $definition['properties'] ?? [],
                $definition['isolated'] ?? [],
                $definition['reset'] ?? [],
                $definition['traits'] ?? [],
            ));
        }
    }

    public function seal(Container $app): void
    {
        $app = self::ensureCoroutineApplication($app);
        $config = $this->config !== [] ? $this->config : (array) $app['config']->get('nitro', []);

        Pools::configure(
            (array) ($config['pools']['defaults'] ?? []),
            (array) ($config['pools']['connections'] ?? []),
        );
        SharedClients::configure((array) ($config['pools'] ?? []));
        KeptConnections::configure((array) ($config['http_client'] ?? []));

        // a deferred provider loaded by a request would register its bindings - and its listeners - for that
        // request alone, and again for the next one
        $app->loadDeferredProviders();

        // services made from the request - the URL generator - are warmed with one for the application's URL, as
        // artisan has; each request hands them its own
        if (!$app->resolved('request')) {
            $app->instance('request', Request::create((string) $app['config']->get('app.url', 'http://localhost')));
        }

        foreach ($this->integrations as $integration) {
            $integration->booted($app);
        }

        $warmed = [...CoroutineState::warmed(), ...($config['state']['warm'] ?? [])];
        foreach ($this->integrations as $integration) {
            $warmed = [...$warmed, ...$integration->warmed()];
        }

        foreach ($warmed as $abstract) {
            try {
                if ($app->bound($abstract)) {
                    $app->make($abstract);
                }
            } catch (Throwable $exception) {
                $this->warnings[] = sprintf('"%s" could not be warmed: %s', $abstract, $exception->getMessage());
            }
        }

        if (($config['concurrency_driver'] ?? true) && class_exists(ConcurrencyManager::class)) {
            $app->afterResolving(ConcurrencyManager::class, static function (ConcurrencyManager $manager): void {
                $manager->extend('coroutine', fn() => new CoroutineDriver());
            });
            if ($app['config']->get('concurrency.default', 'process') === 'process') {
                $app['config']->set('concurrency.default', 'coroutine');
            }
            if ($app->resolved(ConcurrencyManager::class)) {
                $app->make(ConcurrencyManager::class)->extend('coroutine', fn() => new CoroutineDriver());
            }
        }

        $flushed = [...CoroutineState::flushed(), ...($config['state']['flush'] ?? [])];
        foreach ($this->integrations as $integration) {
            $flushed = [...$flushed, ...$integration->flushed()];
        }

        $app->forgetSharedInstances($flushed);
        $app->forgetScopedInstances();

        if (($config['sandbox'] ?? 'shared') === 'isolated') {
            $this->isolate($app, (array) ($config['shared_in_isolation'] ?? []));
        }

        CoroutineLocal::sealAll();

        $resolved = new ReflectionProperty(Facade::class, 'resolvedInstance');
        $resolved->setValue(null, new FacadeInstanceCache($app));
        Facade::setFacadeApplication($app);

        $this->report($app);
    }

    /**
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function services(): array
    {
        $services = CoroutineState::services();
        foreach ((array) ($this->config['state']['services'] ?? []) as $abstract => $definition) {
            if ($definition === false || $definition === null) {
                unset($services[$abstract]);

                continue;
            }

            $services[$abstract] = (array) $definition;
        }

        return $services;
    }

    /**
     * The isolated sandbox: only the services listed stay shared; every other singleton is resolved by each request
     * for itself, as if each request had its own copy of the application. Slower, for applications whose packages
     * keep request state in singletons nobody has audited yet.
     *
     * @param list<string> $shared
     */
    private function isolate(Application $app, array $shared): void
    {
        $keep = array_flip(array_map($app->getAlias(...), [
            'app',
            'config',
            'events',
            'router',
            'routes',
            'db',
            'db.factory',
            'redis',
            'cache',
            'files',
            'log',
            'view.finder',
            'view.engine.resolver',
            'blade.compiler',
            \Illuminate\Contracts\Http\Kernel::class,
            \Illuminate\Contracts\Debug\ExceptionHandler::class,
            \Illuminate\Contracts\Foundation\Application::class,
            \Illuminate\Contracts\Container\Container::class,
            \Illuminate\Container\Container::class,
            \Illuminate\Foundation\PackageManifest::class,
            ...$shared,
        ]));

        foreach (array_keys($app->nitroBaseState()['instances'] ?? []) as $abstract) {
            if (!isset($keep[$abstract])) {
                $app->forgetInstance($abstract);
            }
        }
    }

    private function report(Application $app): void
    {
        if ($this->warnings === [] || !$app->bound(LoggerInterface::class)) {
            return;
        }

        try {
            $logger = $app->make(LoggerInterface::class);
            foreach ($this->warnings as $warning) {
                $logger->warning('[nitromethane] ' . $warning);
            }
        } catch (Throwable) {
            // nothing to log to
        }
    }
}
