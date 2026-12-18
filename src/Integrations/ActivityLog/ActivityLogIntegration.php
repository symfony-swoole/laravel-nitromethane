<?php

declare(strict_types=1);

namespace Nitromethane\Integrations\ActivityLog;

use Nitromethane\Integrations\BaseIntegration;
use Spatie\Activitylog\ActivitylogServiceProvider;

/**
 * spatie/laravel-activitylog: its logging status, causer resolver and buffer are scoped services already, so each
 * request has its own. What is left is the application's: register Activity::beforeLogging() callbacks once, at boot
 * - registered in a middleware, every request adds one more for every request after it - and call activity() where
 * it is needed rather than injecting its services into a singleton.
 */
final class ActivityLogIntegration extends BaseIntegration
{
    public function applies(): bool
    {
        return class_exists(ActivitylogServiceProvider::class);
    }
}
