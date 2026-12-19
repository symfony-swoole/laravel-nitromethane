<?php

declare(strict_types=1);

namespace Nitromethane\Foundation;

use Illuminate\Foundation\Application as LaravelApplication;
use Nitromethane\State\CoroutineLocalObject;
use Nitromethane\State\CoroutineLocalState;

/**
 * Laravel's application, with a container whose request state every request keeps to itself.
 *
 * One container is shared by every coroutine of a worker. What the worker resolved while it booted - the router, the
 * config, the database manager, every warmed singleton - is resolved once and shared. What a request changes in the
 * normal course of serving stays in that request: the request instance, a singleton it resolves for the first time,
 * a rebinding callback or a terminating callback it registers, and the build stack of a service whose constructor
 * waits on I/O while another request resolves something else.
 *
 * Only those properties are coroutine-local (CoroutineLocalState): every access to one goes through a magic method,
 * and the container is the most used object of a request. Its bindings, aliases, extenders, contextual bindings and
 * resolving callbacks are read by every resolution but written while the worker boots: they stay plain properties,
 * shared. A request that binds a service, adds an alias or a resolving callback changes them for every request - the
 * leak detector reports it.
 *
 * Use it in bootstrap/app.php in place of Illuminate\Foundation\Application (php artisan nitro:install does it). An
 * application with its own subclass of Laravel's application extends this one instead.
 */
class Application extends LaravelApplication implements CoroutineLocalObject
{
    use CoroutineLocalState;

    /**
     * The container's and the application's state a request writes as it is served.
     */
    public const array COROUTINE_LOCAL_PROPERTIES = [
        'instances',
        'buildStack',
        'with',
        'reboundCallbacks',
        'terminatingCallbacks',
    ];

    /**
     * Shared state a request should never write: the leak detector reports a request that does.
     */
    public const array SHARED_PROPERTIES = [
        'bindings',
        'methodBindings',
        'scopedInstances',
        'aliases',
        'abstractAliases',
        'extenders',
        'tags',
        'contextual',
        'contextualAttributes',
        'globalBeforeResolvingCallbacks',
        'globalResolvingCallbacks',
        'globalAfterResolvingCallbacks',
        'beforeResolvingCallbacks',
        'resolvingCallbacks',
        'afterResolvingCallbacks',
        'afterResolvingAttributeCallbacks',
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
     * As Laravel's, without writing to the shared alias arrays for an abstract that is no alias - the kernel binds
     * every request's instance this way.
     *
     * @param string $abstract
     * @param mixed $instance
     * @return mixed
     */
    public function instance($abstract, $instance)
    {
        if (isset($this->aliases[$abstract])) {
            return parent::instance($abstract, $instance);
        }

        $isBound = $this->bound($abstract);
        $this->instances[$abstract] = $instance;

        if ($isBound) {
            $this->rebound($abstract);
        }

        return $instance;
    }

    /**
     * The shared container state a request should leave alone, by property: for the leak detector.
     *
     * @return array<string, mixed>
     */
    public function nitroSharedState(): array
    {
        $state = [];
        foreach (self::SHARED_PROPERTIES as $property) {
            if (property_exists($this, $property)) {
                $state[$property] = $this->{$property};
            }
        }

        return $state;
    }

    /**
     * Whether the container holds this very instance outside any request: shared by every request, so a facade may
     * keep it.
     */
    public function isSharedInstance(string $abstract, mixed $instance): bool
    {
        $base = $this->nitroBaseState();
        $abstract = $this->getAlias($abstract);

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
}
