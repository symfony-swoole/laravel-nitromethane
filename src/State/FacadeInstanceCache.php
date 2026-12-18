<?php

declare(strict_types=1);

namespace Nitromethane\State;

use ArrayAccess;
use Nitromethane\Coroutine\Context;
use Nitromethane\Foundation\Application;

/**
 * What facades cache, kept apart per request.
 *
 * Facade::$resolvedInstance is one static array for the whole worker. A facade caches the root it resolved, so the
 * first request to call Request::input() would hand its request to every request after it. This replaces the array:
 * a root the container shares with every request (the base instance) is cached for all of them, and anything else -
 * the request, a per-request service - only for the request that resolved it.
 *
 * @implements ArrayAccess<string, mixed>
 */
final class FacadeInstanceCache implements ArrayAccess
{
    /**
     * @var array<string, mixed>
     */
    private array $shared = [];

    public function __construct(private readonly Application $app) {}

    public function offsetExists(mixed $offset): bool
    {
        return $this->offsetGet($offset) !== null;
    }

    public function offsetGet(mixed $offset): mixed
    {
        for ($scope = Context::current(); $scope !== null; $scope = $scope->parent) {
            $local = $scope->attributes['nitromethane.facades'] ?? [];
            if (array_key_exists($offset, $local)) {
                return $local[$offset];
            }
        }

        return $this->shared[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $scope = Context::current();

        if ($scope === null || $this->app->isSharedInstance((string) $offset, $value)) {
            $this->shared[$offset] = $value;

            return;
        }

        // the scope's own: a coroutine a request started never writes what its request holds
        $scope->attributes['nitromethane.facades'][$offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        $scope = Context::current();
        if ($scope !== null) {
            // a facade swapped for this request only (Facade::swap() in a test of one request) is forgotten here
            $scope->attributes['nitromethane.facades'][$offset] = null;

            return;
        }

        unset($this->shared[$offset]);
    }
}
