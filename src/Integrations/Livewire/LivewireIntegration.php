<?php

declare(strict_types=1);

namespace Nitromethane\Integrations\Livewire;

use Livewire\LivewireManager;
use Nitromethane\Coroutine\Context;
use Nitromethane\Coroutine\Mutex;
use Nitromethane\Foundation\Application;
use Nitromethane\Integrations\BaseIntegration;

use function Livewire\on;

/**
 * livewire/livewire: Livewire keeps what it is rendering in static properties - the component stack, the component a
 * view is bound to, the models it resolved, the assets a page needs, the wire keys of loops - and some of its compiled
 * views write them directly. None of it can be made per request from outside.
 *
 * So the requests that use Livewire take turns, per worker: the first time a request mounts a component or handles a
 * component update, it waits until no other request of the worker is doing Livewire work, and when it ends Livewire's
 * state is flushed for the next one. Requests that do not use Livewire run concurrently as before. Under Octane a
 * worker serves one request at a time anyway; here, only Livewire's requests do.
 *
 * Not supported: wire:stream, which writes to PHP's output rather than the response.
 */
final class LivewireIntegration extends BaseIntegration
{
    public const string MUTEX = 'nitromethane.livewire';

    public function applies(): bool
    {
        return class_exists(LivewireManager::class);
    }

    public function booted(Application $app): void
    {
        $enter = static function (): void {
            $scope = Context::current();
            if ($scope === null || isset($scope->attributes[self::MUTEX])) {
                return;
            }

            $mutex = Mutex::named(self::MUTEX);
            $mutex->acquire();
            $scope->attributes[self::MUTEX] = true;
            $scope->defer(static function () use ($mutex): void {
                try {
                    app('livewire')->flushState();
                } finally {
                    $mutex->release();
                }
            });
        };

        on('request', $enter);
        on('pre-mount', $enter);
        on('hydrate', $enter);
    }

    public function warmed(): array
    {
        return ['livewire.factory', 'livewire.compiler'];
    }
}
