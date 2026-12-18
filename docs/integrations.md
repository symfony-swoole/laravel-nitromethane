# Package integrations

A package works under Nitromethane when it keeps no request's state where other requests running at the same time
can see it: in a singleton the worker shares, or in a static property. Nitromethane's integrations take care of that
for the most used packages, when they are installed. They live in `src/Integrations`; each lists, for its package:

- **services**: shared services whose properties hold a request's state, made coroutine-local (see
  [how it works](how-it-works.md#shared-services-with-request-state));
- **flushed**: services the worker may resolve while booting that belong to one request;
- **warmed**: services resolved while booting and shared by every request;
- **shared by design**: properties the leak detector leaves alone;
- **install** and **booted** hooks, for what needs more.

## What each one does, and what it cannot fix

### laravel/sanctum, laravel/fortify

Nothing to do. Sanctum builds its guard per request from the request; Fortify's controllers take the guard in their
constructors, and each request gets its own controller (the router copies each matched route).

### laravel/passport

The client repository memoises the clients it finds with `once()`. Shared, a revoked client would stay valid in that
worker until it is replaced. It and the authorization server (which holds it) are flushed, so each request resolves
its own; the resource server is warmed, so that the public key is parsed once per worker.

### laravel/socialite

A driver keeps the request it was made with, the user it fetched, its scopes and an HTTP client. Each request (and
each coroutine) gets its own drivers; drivers added with `Socialite::extend()` stay registered.

### inertiajs/inertia-laravel

Inertia's middleware writes the shared props, the asset version, the root view and the URL resolver on the response
factory every request; `withoutSsr()` adds to the SSR gateway's list every request. These are per request.

Avoid `Inertia::share()` at boot with a closure that captures a request.

### spatie/laravel-permission

The registrar holds the team the request works for (`setPermissionsTeamId()`), and its permission caches are filled
by whoever needs them first. The team resolver is per request; loading and forgetting permissions is done by one
coroutine at a time; the wildcard index, which the package caches per user but not per team, is built per call.

A coroutine started by a request (`Co::concurrent()`) starts with no team: set it there too, or keep the team in a
resolver of your own that reads Laravel's `Context`.

`forgetCachedPermissions()` forgets the permissions of the worker that calls it and of the cache; other workers keep
theirs until they reload (`nitro:reload` after changing roles in bulk, or a tick that calls
`clearPermissionsCollection()`).

### spatie/laravel-activitylog

Its status, causer resolver and buffer are scoped services already. Register `Activity::beforeLogging()` callbacks
once, at boot: one registered in a middleware runs for every later request too. Call `activity()` where you log,
rather than injecting its services into a singleton.

### livewire/livewire

Livewire keeps what it renders in static properties - the component stack, the component a view is bound to, the
models it resolved, the assets a page needs, the keys of loops - and some of its compiled views write them directly.
None of that can be made per request from outside the package.

So requests that use Livewire take turns, per worker: the first time a request mounts a component or handles an
update, it waits until no other request of the worker is doing Livewire work; when it ends, Livewire's state is
flushed for the next. Requests that do not use Livewire stay concurrent. A worker serves one Livewire request at a
time - as every Octane worker serves one request at a time - so scale Livewire-heavy applications with workers.

Not supported: `wire:stream`, which writes to PHP's output instead of the response. Register `Livewire::directive()`
and `precompiler()` at boot.

### sentry/sentry-laravel

Sentry keeps the current hub in a static. With sentry/sentry 4.40 or newer, the SDK keeps one per *runtime context*:
each request, task, tick and job starts one (from the worker's), and the container's hub forwards to the current one.
The tracing middleware, which holds the request's transaction, is per request.

Still shared: the spans of Sentry's HTTP client, cache, notifications and Livewire tracing, kept in private stacks
of one object per worker. If requests overlap these calls, turn that tracing off:

```dotenv
SENTRY_TRACE_HTTP_CLIENT_REQUESTS_ENABLED=false
SENTRY_TRACE_CACHE_ENABLED=false
SENTRY_TRACE_NOTIFICATIONS_ENABLED=false
```

An error reported outside a transaction may be named after the route another request matched last.

### laravel/pulse

Pulse buffers a request's entries and ingests them when it ends, turning recording off while it does. Each request
buffers and ingests its own.

### laravel/horizon

The dashboard keeps no request state. `Horizon::cspNonce()` writes a static: publish Horizon's layout and print
`Vite::cspNonce()`, which is per request, instead.

### laravel/telescope, barryvdh/laravel-debugbar

Both collect a request's data in one place per worker and cannot tell requests apart. With coroutines on, Telescope
does not record and the debugbar is off. Serve with `php artisan nitro:start --no-coroutines` to use them locally.

## Writing one

```php
use Nitromethane\Foundation\Application;
use Nitromethane\Integrations\BaseIntegration;

final class TenancyIntegration extends BaseIntegration
{
    public function applies(): bool
    {
        return class_exists(\Acme\Tenancy\Tenancy::class);
    }

    public function services(): array
    {
        // the current tenant is the request's
        return [\Acme\Tenancy\Tenancy::class => ['properties' => ['tenant']]];
    }

    public function booted(Application $app): void
    {
        // anything else: listeners, Lifecycle::wrap(), rebinding a service
    }
}
```

```php
// config/nitro.php
'integrations' => [App\Nitro\TenancyIntegration::class],
```

To find what a package keeps: run its pages concurrently with the [leak detector](../README.md#finding-leaks) on,
and read what it reports; then look for `static::$` and `self::$` writes in its source - a static written while
serving is a leak no configuration can fix.

`properties` keep their value from boot as each request's starting point; list a property in `isolated` too when
each request must start from the service's sealed state instead (connections, buffers - an object there is cloned
for each request), and in `reset` to start every request from a given value. `traits` add methods to the service's
generated subclass, to override what a property cannot express (see `LoadsPermissionsOneAtATime`).
