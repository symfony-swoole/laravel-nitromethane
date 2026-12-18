<?php

declare(strict_types=1);

namespace Nitromethane\Events;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;

/**
 * A request is about to go through the kernel, in its own scope: what listeners set belongs to this request only.
 */
final readonly class RequestReceived
{
    public function __construct(
        public Application $app,
        public Request $request,
    ) {}
}
