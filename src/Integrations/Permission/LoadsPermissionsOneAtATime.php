<?php

declare(strict_types=1);

namespace Nitromethane\Integrations\Permission;

use Illuminate\Database\Eloquent\Model;
use Nitromethane\Coroutine\Mutex;

/**
 * The permission registrar's, so that its shared caches are filled by one coroutine at a time.
 *
 * Loading the permissions waits on the cache and the database, and keeps what it builds in private arrays of the
 * registrar; two coroutines loading at once would mix up what they build and cache the mix for a day. The wildcard
 * index is cached per user but not per team: it is built per call instead.
 *
 * @mixin \Spatie\Permission\PermissionRegistrar
 */
trait LoadsPermissionsOneAtATime
{
    public function getPermissions(array $params = [], bool $onlyOne = false): \Illuminate\Database\Eloquent\Collection
    {
        return Mutex::named('nitromethane.permission')->run(fn() => parent::getPermissions($params, $onlyOne));
    }

    public function forgetCachedPermissions(): bool
    {
        return Mutex::named('nitromethane.permission')->run(fn() => parent::forgetCachedPermissions());
    }

    public function getWildcardPermissionIndex(Model $record): array
    {
        return app($record->getWildcardClass(), ['record' => $record])->getIndex();
    }
}
