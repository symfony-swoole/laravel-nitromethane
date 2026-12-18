<?php

declare(strict_types=1);

namespace Nitromethane\Integrations\Socialite;

use Laravel\Socialite\Contracts\Factory;
use Nitromethane\Integrations\BaseIntegration;

/**
 * laravel/socialite: the manager caches its drivers, and a driver holds the request it was made with, the user it
 * fetched and its HTTP client. Shared - as soon as a provider calls Socialite::extend() - request B's callback would
 * sign in request A's user. Each request (and coroutine) gets its own drivers; the custom creators stay shared.
 */
final class SocialiteIntegration extends BaseIntegration
{
    public function applies(): bool
    {
        return interface_exists(Factory::class);
    }

    public function services(): array
    {
        return [Factory::class => ['properties' => ['drivers'], 'isolated' => ['drivers'], 'reset' => ['drivers' => []]]];
    }

    public function warmed(): array
    {
        return [Factory::class];
    }
}
