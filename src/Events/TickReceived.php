<?php

declare(strict_types=1);

namespace Nitromethane\Events;

use Illuminate\Contracts\Foundation\Application;

final readonly class TickReceived
{
    public function __construct(
        public Application $app,
        public string $name,
    ) {}
}
