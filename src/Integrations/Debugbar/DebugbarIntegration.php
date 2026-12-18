<?php

declare(strict_types=1);

namespace Nitromethane\Integrations\Debugbar;

use Fruitcake\LaravelDebugbar\LaravelDebugbar;
use Nitromethane\Foundation\Application;
use Nitromethane\Integrations\BaseIntegration;

/**
 * barryvdh/laravel-debugbar: one debugbar per worker collects whatever requests do and injects it into the page it
 * renders - with coroutines, another user's queries and session in your page. It is turned off while coroutines are
 * on; serve with --no-coroutines to use it.
 */
final class DebugbarIntegration extends BaseIntegration
{
    public function applies(): bool
    {
        return class_exists(LaravelDebugbar::class);
    }

    public function booted(Application $app): void
    {
        if ((bool) $app['config']->get('nitro.coroutines', true) && $app->bound('debugbar')) {
            $app->make('debugbar')->disable();
        }
    }
}
