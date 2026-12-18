<?php

declare(strict_types=1);

namespace Nitromethane\Foundation;

use Illuminate\Foundation\Application as LaravelApplication;
use Nitromethane\State\CoroutineLocalObject;
use Nitromethane\State\CoroutineLocalState;

/**
 * Laravel's application, with a container that every request sees as its own copy.
 *
 * One container is shared by every coroutine of a worker. What the worker resolved while it booted - the router, the
 * config, the database manager, every warmed singleton - is resolved once and shared. Everything a request changes in
 * the container stays in that request: the request instance, a singleton it resolves for the first time, a binding
 * it adds, a terminating callback it registers, and the build stack of a service whose constructor waits on I/O while
 * another request resolves something else.
 *
 * The container's state is coroutine-local (CoroutineLocalState): PHP copies its arrays only when a request writes to
 * them, so a request that only reads holds no copy at all. Outside a request - booting, the console, tests that do not
 * enter a scope - it is the plain container.
 *
 * Use it in bootstrap/app.php in place of Illuminate\Foundation\Application (php artisan nitro:install does it). An
 * application with its own subclass of Laravel's application extends this one instead.
 */
class Application extends LaravelApplication implements CoroutineLocalObject
{
    use CoroutineLocalState;

    /**
     * The container's and the application's state a request can change.
     */
    public const array COROUTINE_LOCAL_PROPERTIES = [
        // the container
        'resolved',
        'bindings',
        'methodBindings',
        'instances',
        'scopedInstances',
        'aliases',
        'abstractAliases',
        'extenders',
        'tags',
        'buildStack',
        'with',
        'contextual',
        'contextualAttributes',
        'checkedForAttributeBindings',
        'checkedForSingletonOrScopedAttributes',
        'reboundCallbacks',
        'globalBeforeResolvingCallbacks',
        'globalResolvingCallbacks',
        'globalAfterResolvingCallbacks',
        'beforeResolvingCallbacks',
        'resolvingCallbacks',
        'afterResolvingCallbacks',
        'afterResolvingAttributeCallbacks',
        // the application
        'terminatingCallbacks',
        'serviceProviders',
        'loadedProviders',
        'deferredServices',
    ];

    /**
     * @param string|null $basePath
     */
    public function __construct($basePath = null)
    {
        $this->nitroDetach(array_values(array_filter(
            self::COROUTINE_LOCAL_PROPERTIES,
            static fn(string $property): bool => property_exists(LaravelApplication::class, $property),
        )));

        parent::__construct($basePath);
    }

    /**
     * Whether the container holds this very instance outside any request: shared by every request, so a facade may
     * keep it.
     */
    public function isSharedInstance(string $abstract, mixed $instance): bool
    {
        $base = $this->nitroBaseState();
        $abstract = $this->baseAlias($abstract, $base['aliases'] ?? []);

        return isset($base['instances'][$abstract]) && $base['instances'][$abstract] === $instance;
    }

    /**
     * Forgets instances the worker resolved while it booted but which belong to a single request: each request
     * resolves its own.
     *
     * @param list<string> $abstracts
     */
    public function forgetSharedInstances(array $abstracts): void
    {
        foreach ($abstracts as $abstract) {
            $this->forgetInstance($this->getAlias($abstract));
        }
    }

    /**
     * @param array<string, string> $aliases
     */
    private function baseAlias(string $abstract, array $aliases): string
    {
        while (isset($aliases[$abstract]) && $aliases[$abstract] !== $abstract) {
            $abstract = $aliases[$abstract];
        }

        return $abstract;
    }
}
