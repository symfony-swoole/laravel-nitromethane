<?php

declare(strict_types=1);

namespace Nitromethane\Runtime;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Client\Factory as HttpClientFactory;
use Nitromethane\Filesystem\PoolsDisks;
use Nitromethane\HttpClient\KeepsConnections;
use Nitromethane\Laravel\CompilesOneViewAtATime;
use Nitromethane\Laravel\HandsEachRequestItsOwnRoute;
use Nitromethane\Laravel\KeepsLogContextPerRequest;
use Nitromethane\Mail\PoolsMailTransports;
use Nitromethane\Redis\PoolsRedisConnections;

/**
 * Which of Laravel's shared services keep state of a single request, and where.
 *
 * The container already keeps apart what each request resolves (Foundation\Application). What is left is state
 * inside services every request shares: the router's current route, the translator's locale, the view factory's
 * sections. Each service listed here is copied, as the container builds it, into a subclass whose listed properties
 * are coroutine-local (State\CoroutineLocal).
 *
 * config/nitro.php adds to these (state.services) and may replace any of them by its service id.
 */
final class CoroutineState
{
    /**
     * @return array<string, array{
     *     properties?: list<string>,
     *     isolated?: list<string>,
     *     reset?: array<string, mixed>,
     *     traits?: list<trait-string>,
     * }>
     */
    public static function services(): array
    {
        return [
            // the matched route and the request being routed; every request gets a copy of the route it matched
            'router' => [
                'properties' => ['current', 'currentRequest'],
                'traits' => [HandsEachRequestItsOwnRoute::class],
            ],
            // the request URLs are made for, and what URL::defaults(), URL::forceRootUrl() and forceScheme() set
            'url' => [
                'properties' => ['request', 'cachedRoot', 'cachedScheme', 'routeGenerator', 'forcedRoot', 'forceScheme'],
            ],
            // App::setLocale() in a middleware; the loaded translations stay shared
            'translator' => ['properties' => ['locale']],
            // what a view being rendered builds up, and View::share() in a middleware
            'view' => [
                'properties' => [
                    'shared',
                    'renderCount',
                    'renderedOnce',
                    'componentStack',
                    'componentData',
                    'currentComponentData',
                    'slots',
                    'slotStack',
                    'fragments',
                    'fragmentStack',
                    'sections',
                    'sectionStack',
                    'loopsStack',
                    'pushes',
                    'prepends',
                    'pushStack',
                    'translationReplacements',
                ],
            ],
            'blade.compiler' => ['traits' => [CompilesOneViewAtATime::class]],
            // the guards hold the signed-in user; each request builds its own, with the drivers registered at boot.
            // shouldUse() - the auth middleware - sets the user resolver anew
            'auth' => ['properties' => ['guards', 'userResolver'], 'reset' => ['guards' => []]],
            // the session stores hold the session's attributes
            'session' => ['properties' => ['drivers'], 'reset' => ['drivers' => []]],
            // Cookie::queue()
            'cookie' => ['properties' => ['queued']],
            // Event::defer()
            'events' => ['properties' => ['deferredEvents', 'deferringEvents', 'eventsToDefer']],
            // Log::withContext() and Log::shareContext()
            'log' => ['properties' => ['sharedContext'], 'traits' => [KeepsLogContextPerRequest::class]],
            // a mailer per coroutine that sends, and a disk per coroutine that uses it; the connections and clients
            // behind them are kept by the worker's pools
            'mail.manager' => [
                'properties' => ['mailers'],
                'isolated' => ['mailers'],
                'reset' => ['mailers' => []],
                'traits' => [PoolsMailTransports::class],
            ],
            'filesystem' => [
                'properties' => ['disks'],
                'isolated' => ['disks'],
                'reset' => ['disks' => []],
                'traits' => [PoolsDisks::class],
            ],
            // DB::afterCommit() and the open transactions, per coroutine as its connections are
            'db.transactions' => [
                'properties' => ['committedTransactions', 'pendingTransactions', 'currentTransaction'],
                'isolated' => ['committedTransactions', 'pendingTransactions', 'currentTransaction'],
            ],
            'redis' => ['traits' => [PoolsRedisConnections::class]],
            // connections kept from one request to the next
            HttpClientFactory::class => ['traits' => [KeepsConnections::class]],
            // the CSP nonce, the preloaded assets of the Link header, and the entry points of the page
            Vite::class => [
                'properties' => [
                    'nonce',
                    'integrityKey',
                    'entryPoints',
                    'hotFile',
                    'buildDirectory',
                    'manifestFilename',
                    'assetPathResolver',
                    'scriptTagAttributesResolvers',
                    'styleTagAttributesResolvers',
                    'preloadTagAttributesResolvers',
                    'preloadedAssets',
                    'prefetchStrategy',
                    'prefetchConcurrently',
                    'prefetchEvent',
                ],
            ],
            HttpKernel::class => ['properties' => ['requestStartedAt']],
        ];
    }

    /**
     * Instances the worker may resolve while it boots that belong to a single request: forgotten once it has booted,
     * so that each request resolves its own. Laravel's own scoped() services are forgotten as well.
     *
     * @return list<string>
     */
    public static function flushed(): array
    {
        return [
            'request',
            'session.store',
            'auth.driver',
            'redirect',
            'mailer',
            \Illuminate\Routing\Route::class,
            \Illuminate\Contracts\Auth\Authenticatable::class,
        ];
    }

    /**
     * Services resolved as the worker boots, shared by every request from then on rather than resolved by the first
     * request to need them (which keeps it for itself).
     *
     * @return list<string>
     */
    public static function warmed(): array
    {
        return [
            'auth',
            'cache',
            'cache.store',
            'config',
            'cookie',
            'db',
            'db.factory',
            'db.transactions',
            'encrypter',
            'events',
            'files',
            'filesystem',
            'hash',
            'log',
            'mail.manager',
            'router',
            'routes',
            'session',
            'translator',
            'url',
            'validator',
            'view',
            'blade.compiler',
            Vite::class,
        ];
    }
}
