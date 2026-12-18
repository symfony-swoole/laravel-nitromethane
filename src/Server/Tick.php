<?php

declare(strict_types=1);

namespace Nitromethane\Server;

use Closure;

final class Tick
{
    public float $interval = 1.0;

    public bool $immediate = false;

    public function __construct(
        public readonly string $name,
        public readonly Closure $callback,
    ) {}

    public function seconds(float $seconds): self
    {
        $this->interval = $seconds;

        return $this;
    }

    public function immediate(): self
    {
        $this->immediate = true;

        return $this;
    }
}
