<?php

declare(strict_types=1);

namespace Nitromethane\Integrations;

use Nitromethane\Foundation\Application;

/**
 * An integration that needs nothing beyond what it overrides.
 */
abstract class BaseIntegration implements Integration
{
    public function services(): array
    {
        return [];
    }

    public function flushed(): array
    {
        return [];
    }

    public function warmed(): array
    {
        return [];
    }

    public function sharedByDesign(): array
    {
        return [];
    }

    public function install(Application $app): void {}

    public function booted(Application $app): void {}
}
