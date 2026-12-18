<?php

declare(strict_types=1);

namespace Nitromethane\Integrations\Pulse;

use Laravel\Pulse\Pulse;
use Nitromethane\Integrations\BaseIntegration;

/**
 * laravel/pulse: Pulse buffers the entries a request records and ingests them when it ends, turning recording off
 * while it does. Shared, one request's ingest would take another's entries and leave recording off for the worker.
 * Each request buffers its own.
 */
final class PulseIntegration extends BaseIntegration
{
    public function applies(): bool
    {
        return class_exists(Pulse::class);
    }

    public function services(): array
    {
        return [
            Pulse::class => [
                'properties' => ['entries', 'lazy', 'shouldRecord', 'rememberedUserId', 'evaluatingBuffer'],
                'isolated' => ['entries', 'lazy', 'rememberedUserId', 'evaluatingBuffer'],
                'reset' => ['rememberedUserId' => null, 'evaluatingBuffer' => false],
            ],
        ];
    }
}
