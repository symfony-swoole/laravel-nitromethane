<?php

declare(strict_types=1);

namespace Nitromethane\Integrations\Sentry;

use Nitromethane\Coroutine\Context;
use Sentry\State\RuntimeContext;
use Sentry\State\RuntimeContextStorageInterface;

/**
 * Sentry's runtime context of the current request (or task, tick, job): kept in its scope. A coroutine the request
 * started reports to the request's context. Outside a scope, Sentry's own default context.
 */
final class ScopeContextStorage implements RuntimeContextStorageInterface
{
    private const string KEY = 'sentry.runtime_context';

    private ?RuntimeContext $outside = null;

    public function get(): ?RuntimeContext
    {
        for ($scope = Context::current(); $scope !== null; $scope = $scope->parent) {
            if (isset($scope->attributes[self::KEY])) {
                return $scope->attributes[self::KEY];
            }
        }

        return Context::current() === null ? $this->outside : null;
    }

    public function set(RuntimeContext $runtimeContext): void
    {
        $scope = Context::current();
        if ($scope === null) {
            $this->outside = $runtimeContext;

            return;
        }

        $scope->attributes[self::KEY] = $runtimeContext;
    }

    public function remove(): ?RuntimeContext
    {
        $scope = Context::current();
        if ($scope === null) {
            $context = $this->outside;
            $this->outside = null;

            return $context;
        }

        $context = $scope->attributes[self::KEY] ?? null;
        unset($scope->attributes[self::KEY]);

        return $context;
    }
}
