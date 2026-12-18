<?php

declare(strict_types=1);

namespace Nitromethane\Integrations\Permission;

use Illuminate\Contracts\Auth\Access\Gate;
use Nitromethane\Integrations\BaseIntegration;
use Spatie\Permission\PermissionRegistrar;

/**
 * spatie/laravel-permission: the registrar is one per worker, and holds the team of the request
 * (setPermissionsTeamId()) - request B's team would be request A's for every check after A's next query. The team
 * resolver is per request, and the permissions the registrar caches are loaded by one coroutine at a time.
 *
 * Each worker loads the permissions once and keeps them, as under Octane: forgetCachedPermissions() forgets them in
 * the worker that calls it (and in the shared cache), other workers keep theirs until they are reloaded.
 */
final class PermissionIntegration extends BaseIntegration
{
    public function applies(): bool
    {
        return class_exists(PermissionRegistrar::class);
    }

    public function services(): array
    {
        return [
            PermissionRegistrar::class => [
                'properties' => ['teamResolver', 'teams', 'permissionClass', 'roleClass', 'teamClass'],
                // the resolver holds the team id: each request starts from a copy of the one the worker booted with
                'isolated' => ['teamResolver'],
                'traits' => [LoadsPermissionsOneAtATime::class],
            ],
        ];
    }

    public function warmed(): array
    {
        // resolving the gate resolves the registrar; a gate first resolved by a request would clear the shared
        // registrar's permissions on every request
        return [Gate::class, PermissionRegistrar::class];
    }
}
