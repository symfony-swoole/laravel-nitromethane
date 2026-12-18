<?php

declare(strict_types=1);

namespace Nitromethane\Integrations\Telescope;

use Laravel\Telescope\Telescope;
use Nitromethane\Foundation\Application;
use Nitromethane\Integrations\BaseIntegration;
use Psr\Log\LoggerInterface;

/**
 * laravel/telescope: Telescope queues entries in static properties and turns recording off and on around its own
 * writes, which wait on the database. Requests running at once mix their entries into each other's batches, lose
 * them, and can leave recording off for good. With coroutines on, Telescope does not record; for local debugging,
 * serve with --no-coroutines, where it records each request.
 */
final class TelescopeIntegration extends BaseIntegration
{
    public function applies(): bool
    {
        return class_exists(Telescope::class);
    }

    public function booted(Application $app): void
    {
        if (!(bool) $app['config']->get('nitro.coroutines', true)) {
            return;
        }

        Telescope::stopRecording();

        if ((bool) $app['config']->get('telescope.enabled', false)) {
            $app->make(LoggerInterface::class)->warning(
                '[nitromethane] Telescope does not record while coroutines are on; serve with --no-coroutines to use it.',
            );
        }
    }
}
