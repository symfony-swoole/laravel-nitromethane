<?php

declare(strict_types=1);

namespace Nitromethane\Integrations\Inertia;

use Inertia\ResponseFactory;
use Inertia\Ssr\HttpGateway;
use Nitromethane\Integrations\BaseIntegration;

/**
 * inertiajs/inertia-laravel: Inertia's middleware shares the page's props, version, root view and URL resolver on the
 * response factory every request - which is a singleton, shared by every request as soon as anything touches it at
 * boot (Inertia::share() in a provider). Request B's middleware would overwrite request A's shared user and errors
 * while A's controller waits on a query.
 */
final class InertiaIntegration extends BaseIntegration
{
    public function applies(): bool
    {
        return class_exists(ResponseFactory::class);
    }

    public function services(): array
    {
        return [
            ResponseFactory::class => [
                'properties' => ['sharedProps', 'rootView', 'version', 'encryptHistory', 'urlResolver', 'componentTransformer'],
            ],
            // withoutSsr() merges into "except" on every request: on a shared gateway, without end
            HttpGateway::class => ['properties' => ['except', 'disabled', 'requestConfigurator']],
        ];
    }

    public function sharedByDesign(): array
    {
        return ['Inertia\DevTools\EntryStore::$suppressedUntil'];
    }
}
