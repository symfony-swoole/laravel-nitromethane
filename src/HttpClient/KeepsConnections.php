<?php

declare(strict_types=1);

namespace Nitromethane\HttpClient;

/**
 * The HTTP client factory's, so that Http::get() and the others use a connection an earlier call left open
 * (KeptConnections). Http::pool(), Http::fake() and a handler the application sets work as they do without it.
 *
 * @mixin \Illuminate\Http\Client\Factory
 */
trait KeepsConnections
{
    protected function newPendingRequest()
    {
        $request = parent::newPendingRequest();
        $handler = KeptConnections::handler();

        return $handler === null ? $request : $request->setHandler($handler);
    }
}
