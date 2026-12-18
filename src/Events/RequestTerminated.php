<?php

declare(strict_types=1);

namespace Nitromethane\Events;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The response is sent and the kernel has terminated; the request's scope closes next.
 */
final readonly class RequestTerminated
{
    public function __construct(
        public Application $app,
        public Request $request,
        public Response $response,
    ) {}
}
