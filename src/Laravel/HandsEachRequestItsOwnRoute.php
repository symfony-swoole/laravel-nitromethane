<?php

declare(strict_types=1);

namespace Nitromethane\Laravel;

use Illuminate\Routing\Route;

/**
 * The router's, so that every request gets a route of its own.
 *
 * The route collection holds one Route object per route, and matching a request binds the request's parameters to
 * that object. Two requests matching the same route would share it, and the one that bound last would hand its
 * parameters to the other at the other's next read - after a query, say. The matched route is copied before anything
 * runs that could switch coroutines; nothing between the match and the copy waits on I/O.
 *
 * @mixin \Illuminate\Routing\Router
 */
trait HandsEachRequestItsOwnRoute
{
    protected function findRoute($request)
    {
        $route = clone parent::findRoute($request);
        // a controller instance cached on the shared route would serve every request: each gets its own
        $route->controller = null;

        $this->current = $route;
        $this->container->instance(Route::class, $route);

        return $route;
    }
}
