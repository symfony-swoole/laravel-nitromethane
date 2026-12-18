<?php

declare(strict_types=1);

namespace Nitromethane\Events;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class RequestHandled
{
    public function __construct(
        public Application $app,
        public Request $request,
        public Response $response,
    ) {}
}
