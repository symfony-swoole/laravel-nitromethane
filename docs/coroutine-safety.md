# Writing coroutine-safe code

One rule: **between two waits, another request may run.** A wait is anything the extension makes non-blocking: a
query, a Redis command, an HTTP call, reading a file, `Co::sleep()`. Code with no wait in it runs to the end before
any other coroutine of the worker runs.

## Singletons

```php
// Not safe: the first request's user is every request's user
$this->app->singleton(CurrentTeam::class, fn ($app) => new CurrentTeam($app['auth']->user()->team));
```

A singleton resolved while the worker boots - by a provider's `boot()`, by `state.warm`, by anything they call - is
shared by every request. Keep it free of request data, or make the property coroutine-local:

```php
// config/nitro.php
'state' => [
    'services' => [
        CurrentTeam::class => ['properties' => ['team']],
    ],
],
```

A singleton resolved for the first time *during* a request belongs to that request. That makes most request-bound
singletons safe without any change - but a single `app(CurrentTeam::class)` in a service provider's `boot()` shares
it. The [leak detector](../README.md#finding-leaks) finds these.

A singleton that captures the request (or another per-request object) in its constructor keeps it forever:

```php
// Not safe
public function __construct(private Request $request) {}

// Safe: ask for it when needed
public function current(): Team
{
    return request()->user()->team;
}
```

## Static properties

There is one value per process, for every request at once. None of these are safe while a request runs:

```php
static::$current = $tenant;
Model::unguard();
Carbon::setTestNow($now);
Number::useLocale($locale);
Model::withoutEvents(fn () => $order->save());   // other requests' models fire no events meanwhile
```

Keep request state in the container (resolved per request), in Laravel's `Context` facade (per request), or in a
coroutine-local property.

## Critical sections

```php
// Not safe: two requests both read 9, both write 10
$count = Cache::get('count');
Cache::put('count', $count + 1);

// Safe
Cache::increment('count');
```

For data the database or Redis hold, use what they offer: transactions, `lockForUpdate()`, atomic increments,
`Cache::lock()`. For state of the worker itself (a static cache that is filled on first use, say):

```php
Co::critical('reports.templates', function () {
    // one coroutine of the worker at a time
});
```

## The request

Never read `$_SERVER`, `$_GET`, `$_POST`, `$_COOKIE`, `$_FILES` or `$_SESSION`: they are one per process, and
Nitromethane does not fill them. Everything is on the request.

## Output

`echo` belongs to the coroutine that echoes: OpenSwoole and Swoole keep an output buffer per coroutine. `exit()` and
`die()` end the request with whatever was sent, not the worker.

## Long work

Work that needs no response - a webhook to call, a report to build - goes after the response with `Co::defer()`, to a
task worker with `Nitro::tasks()->dispatch()`, or to a queue. CPU-heavy work blocks the worker for everyone: give it
to a task worker or a queue.

## Checklist

- [ ] `bootstrap/app.php` creates `Nitromethane\Foundation\Application`
- [ ] no request data in singletons that may be resolved at boot; the leak detector is quiet in staging
- [ ] no static properties written while serving
- [ ] read-then-write on shared data uses transactions, locks or atomic operations
- [ ] no superglobals
- [ ] a concurrent test for what matters most: users, tenants, locales, carts
- [ ] pool sizes × workers fit what the database allows
