<?php

declare(strict_types=1);

namespace Nitromethane\Integrations\Sentry;

use Nitromethane\Foundation\Application;
use Nitromethane\Integrations\BaseIntegration;
use Nitromethane\Server\Lifecycle;
use Sentry\SentrySdk;
use Sentry\State\HubAdapter;
use Sentry\State\HubInterface;

/**
 * sentry/sentry-laravel: Sentry keeps the current hub - its scope, breadcrumbs, user and transaction - in a static.
 * The SDK can keep one per "runtime context" instead: each request, task, tick and job gets a context of its own
 * (ScopeContextStorage), started from the worker's, and the container hands out a hub that forwards to the current
 * one. The tracing middleware, which keeps the request's transaction in its properties, is each request's own.
 *
 * Still shared: Sentry's HTTP client, cache, notification and Livewire tracing keep their spans in private stacks of
 * one object per worker - turn them off (SENTRY_TRACE_HTTP_CLIENT_REQUESTS_ENABLED=false and the others) if requests
 * overlap their traced calls. An error with no transaction is named after the route a concurrent request matched last.
 */
final class SentryIntegration extends BaseIntegration
{
    public function applies(): bool
    {
        return class_exists(SentrySdk::class) && method_exists(SentrySdk::class, 'setRuntimeContextStorage');
    }

    public function flushed(): array
    {
        return ['Sentry\Laravel\Tracing\Middleware'];
    }

    public function sharedByDesign(): array
    {
        // reset by every runtime context that starts, for the whole process
        return [
            'Sentry\ErrorHandler::$disableFatalErrorHandler',
            'Sentry\ErrorHandler::$didIncreaseMemoryLimit',
            // the context outside any request's, made by whichever coroutine asks first
            'Sentry\State\RuntimeContextManager::globalContext',
        ];
    }

    public function booted(Application $app): void
    {
        SentrySdk::setRuntimeContextStorage(new ScopeContextStorage());

        // what holds the hub - the container, the log channel's handler - forwards to the current context's
        foreach (['sentry', HubInterface::class] as $abstract) {
            if ($app->bound($abstract)) {
                $app->instance($abstract, HubAdapter::getInstance());
            }
        }

        if (class_exists(\Sentry\Laravel\Features\CacheIntegration::class)) {
            // the worker runs from the command line, where Sentry would not mask session keys
            \Closure::bind(static function (): void {
                static::$detectSessionKeyOnConsole = true;
            }, null, \Sentry\Laravel\Features\CacheIntegration::class)();
        }

        Lifecycle::wrap(static function (string $kind, string $name, \Closure $next): mixed {
            SentrySdk::startContext();

            try {
                return $next();
            } finally {
                SentrySdk::endContext();
            }
        });
    }
}
