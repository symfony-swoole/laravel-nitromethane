<?php

declare(strict_types=1);

namespace Nitromethane\Integrations;

/**
 * The integrations that apply to the application: Nitromethane's own for the packages installed, and those
 * config/nitro.php lists.
 */
final class Integrations
{
    /**
     * @return list<class-string<Integration>>
     */
    public static function defaults(): array
    {
        return [
            ActivityLog\ActivityLogIntegration::class,
            Debugbar\DebugbarIntegration::class,
            Inertia\InertiaIntegration::class,
            Livewire\LivewireIntegration::class,
            Passport\PassportIntegration::class,
            Permission\PermissionIntegration::class,
            Pulse\PulseIntegration::class,
            Sentry\SentryIntegration::class,
            Socialite\SocialiteIntegration::class,
            Telescope\TelescopeIntegration::class,
        ];
    }

    /**
     * @param list<class-string<Integration>> $configured
     * @param list<class-string<Integration>> $disabled
     * @return list<Integration>
     */
    public static function resolve(array $configured = [], array $disabled = []): array
    {
        $integrations = [];
        foreach (array_unique([...self::defaults(), ...$configured]) as $class) {
            if (in_array($class, $disabled, true)) {
                continue;
            }

            $integration = new $class();
            if ($integration->applies()) {
                $integrations[] = $integration;
            }
        }

        return $integrations;
    }
}
