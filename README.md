# Nitromethane

Laravel on [OpenSwoole](https://openswoole.com/) and [Swoole](https://wiki.swoole.com/en/), with coroutines.

Like Octane, Nitromethane boots your application once per worker and keeps it in memory. Unlike Octane, a worker
does not serve one request at a time: while one request waits on the database, Redis or an HTTP call, the worker
serves others. A few workers handle the traffic that needed dozens of PHP-FPM processes, and inside one request you
can wait on several queries or HTTP calls at once.

```php
use Nitromethane\Coroutine\Co;

[$user, $orders, $invoices] = Co::concurrent([
    fn () => Http::get("https://crm.example/users/{$id}")->json(),
    fn () => Order::where('user_id', $id)->latest()->get(),
    fn () => Invoice::where('user_id', $id)->unpaid()->get(),
]);
```

Three waits, one round trip. Each callback sees the request, the signed-in user and the locale, and has its own
database connection.

## Contents

- [Requirements](#requirements)
- [Quick start](#quick-start)
- [How requests stay apart](#how-requests-stay-apart)
- [Making your application coroutine-safe](#making-your-application-coroutine-safe)
- [Concurrency inside a request](#concurrency-inside-a-request)
- [Connection pools](#connection-pools)
- [Finding leaks](#finding-leaks)
- [Testing](#testing)
- [The server](#the-server)
- [Packages](#packages)
- [Coming from Octane](#coming-from-octane)
- [Limitations](#limitations)

Deeper reading: [how it works](docs/how-it-works.md), [writing coroutine-safe code](docs/coroutine-safety.md),
[package integrations](docs/integrations.md).

## Requirements

- PHP 8.4 or 8.5
- Laravel 12 or 13
- One of the extensions:
  - OpenSwoole `^26.11.1`
  - Swoole `^6.3.0`
- phpredis for pooled Redis connections (Predis connections work, but are shared by the requests of a worker)

## Quick start

```bash
composer require swoole-bundle/laravel-nitromethane
php artisan nitro:install
php artisan nitro:start
```

`nitro:install` publishes `config/nitro.php` and changes one line of `bootstrap/app.php`: the application is
created from `Nitromethane\Foundation\Application` instead of `Illuminate\Foundation\Application`. That class is
Laravel's application, with a container that every request sees as its own copy. If your application has its own
application class, extend `Nitromethane\Foundation\Application` instead.

Open http://127.0.0.1:8000. During development, `php artisan nitro:start --watch` reloads the workers when a file
changes.

Then, before production: read [Making your application coroutine-safe](#making-your-application-coroutine-safe), turn
on the [leak detector](#finding-leaks) in staging, and write a few [concurrent tests](#testing).

## How requests stay apart

Octane can reuse one application between requests because it runs them one after another and resets what a request
changed. With coroutines, requests run *at the same time* in one process: resetting between them is not possible.
Nitromethane keeps each request's state apart instead.

**One container, with each request's instances its own.** The worker boots the application and resolves the
services it shares - the router, the configuration, the database manager, everything in `state.warm`. That is the
*base*. What a request puts in the container stays its own: the request instance, a singleton it resolves for the
first time, a rebinding or terminating callback. PHP copies arrays on write, so a request that only reads costs
nothing. Bindings, aliases and resolving callbacks are registered while the worker boots and shared: a request that
binds a service at runtime changes it for every request, and the leak detector reports it.

**Laravel's shared services keep request state per request.** Some services are shared but hold a request's state:
the router's current route, the translator's locale, the view factory's sections, the auth guards, the queued
cookies, `URL::defaults()`, `Log::withContext()`, Vite's CSP nonce, `config([...])` at runtime. As the container
builds them, Nitromethane copies them into subclasses whose request state is *coroutine-local*: each request reads and
writes its own copy, and the base keeps what the worker booted with. Routes are copied before each request binds its
parameters to them.

**Facades** cache a root shared by every request, and a per-request root (the request, a per-request service) only
for the request that resolved it.

**Connections** are per coroutine: each one borrows a PDO or a phpredis client from the worker's pool when it first
needs one, and gives it back when it ends. Transactions, the query log and `DB::afterCommit()` are per coroutine too.

The full picture, and what each piece costs: [docs/how-it-works.md](docs/how-it-works.md).

## Making your application coroutine-safe

Laravel's own code is handled. Your code and your packages need a look - the same look Octane asks for, with one
more rule: *between two waits, another request may run*.

- **No request data in singletons.** A singleton resolved while the worker boots (or listed in `state.warm`) is
  shared by every request. Don't keep the user, the request, the tenant or anything request-specific in its
  properties. A singleton first resolved *during* a request is that request's own - but don't rely on it: something
  else may warm it.
- **No bindings while serving.** `app()->bind()`, `singleton()`, `alias()`, `extend()` and resolving callbacks
  belong in service providers. Put a request's own object in the container with `app()->instance()`, which stays
  that request's.
- **No request data in static properties.** Statics are one per process, for every request at once.
  `Model::unguard()`, `Carbon::setTestNow()`, `Model::withoutEvents()` around code that queries, a static cache keyed
  by nothing: each of them leaks between concurrent requests.
- **Critical sections.** Code that reads shared state, waits (a query, an HTTP call), then writes based on what it
  read can be interleaved with another request doing the same. Use the database (transactions, locks) for shared
  data, and `Co::critical('name', fn () => ...)` for worker-local state.
- **No superglobals.** `$_SERVER`, `$_GET`, `$_COOKIE` and `$_SESSION` are one per process: use the request.
- **Make your own stateful services coroutine-local** in `config/nitro.php`:

  ```php
  'state' => [
      'services' => [
          App\Tenancy\TenantManager::class => ['properties' => ['current']],
      ],
  ],
  ```

More, with examples: [docs/coroutine-safety.md](docs/coroutine-safety.md).

## Concurrency inside a request

```php
use Nitromethane\Coroutine\Co;
use Illuminate\Support\Facades\Concurrency;

Co::concurrent([...]);              // wait on all of them, results under their keys
Co::concurrent([...], timeout: 2);  // ... for at most 2 seconds
Co::go(fn () => ...);               // start it and go on
Co::defer(fn () => ...);            // after the response is sent
Co::sleep(0.1);                     // wait without blocking the worker
Co::critical('name', fn () => ...); // one coroutine of the worker at a time

Concurrency::run([...]);            // Laravel's facade, on coroutines while serving
```

The callbacks see the request that started them - its container instances, user, locale - and get connections of
their own. Outside the server and `nitro:work` (artisan, `queue:work`, a test) they run one after another.

While serving, Laravel's `Concurrency` facade uses the `coroutine` driver instead of forking processes, unless
`config/concurrency.php` names another default.

## Connection pools

Each coroutine that queries borrows a connection from its worker's pool and gives it back when it ends. A worker
keeps at most `pools.defaults.size` connections per pool open; a coroutine asking for one more waits. Multiply by the
number of workers for what the database sees.

```php
'pools' => [
    'defaults' => ['size' => 10, 'wait_timeout' => 3.0, 'idle_timeout' => 60.0],
    'connections' => [
        'database.mysql' => ['size' => 20],  // both of a connection's pools, write and read
        'redis.default' => ['size' => 20],
    ],
],
```

SMTP and mail API connections (`mail.<mailer>`) and S3, FTP and SFTP disks (`filesystem.<disk>`) are pooled as well.

A connection given back inside a transaction is rolled back. SQLite connections get a pool of one per worker: SQLite
takes one writer at a time, and a coroutine waiting on its lock would block the whole worker.

Laravel's HTTP client keeps its connections as well: `Http::get()` uses one an earlier call to the same host left open,
rather than open one for every call. Nothing waits for one here; `http_client` in the configuration says for how long
an unused one is kept, and turns it off.

What the extension makes non-blocking: MySQL (mysqlnd), Redis (phpredis, Predis), HTTP (curl, Guzzle), sockets and
streams on both engines; PostgreSQL only with Swoole (`--enable-swoole-pgsql`). A driver that blocks still works, it
just serves one coroutine at a time.

## Finding leaks

The leak detector compares the shared services (and the static properties of your classes) before and after each
burst of requests, and logs every property a request changed in state all requests share:

```
[nitromethane] Shared state changed by a request: App\Services\Cart::items, while serving GET /cart, GET /checkout.
```

Turn it on in development and staging:

```dotenv
NITRO_LEAK_DETECTION=true
```

It costs a walk over the shared objects around every burst: not for production. Caches that are fine to share go to
`leak_detection.ignore`.

## Testing

Run requests at the same time in your own test suite, the way a worker would:

```php
use Nitromethane\Testing\WithCoroutines;

class ProfileTest extends TestCase
{
    use WithCoroutines;

    public function test_users_never_see_each_other(): void
    {
        [$alice, $bob] = $this->concurrently([
            fn () => $this->actingAs($this->alice)->get('/profile'),
            fn () => $this->actingAs($this->bob)->get('/profile'),
        ]);

        $alice->assertSee('Alice')->assertDontSee('Bob');
        $bob->assertSee('Bob')->assertDontSee('Alice');
    }
}
```

Make the requests wait between writing and reading state (a query does, `Co::sleep()` does), so that the others run
in between. Without the extension installed, the tests are skipped.

Outside Laravel's test case, `Nitromethane\Testing\ConcurrentRequests::boot(base_path())->run([...])` does the same
with plain requests.

## The server

| Command | |
|---|---|
| `nitro:start` | `--host`, `--port`, `--workers`, `--task-workers`, `--max-requests`, `--no-coroutines`, `--watch` |
| `nitro:stop` | finishes the requests being served, then stops |
| `nitro:reload` | replaces the workers; new ones load your code anew (`--tasks`: only the task workers) |
| `nitro:status` | |
| `nitro:work` | handles queued jobs, many at once in one process: [Queue workers](#queue-workers) |

The server serves the files of `public/` itself (never PHP files), answers requests with your application, and
optionally writes an access log. Its settings, and every OpenSwoole/Swoole setting, are in `config/nitro.php`.

Beyond requests:

```php
use Nitromethane\Facades\Nitro;

Nitro::tasks()->dispatch(fn () => ...);       // in a task worker, now
Nitro::tasks()->run(['a' => fn () => ..., 'b' => fn () => ...]); // in task workers, wait for the results
Nitro::tick('metrics', fn () => ...)->seconds(10);  // every 10 s, in the first worker
Nitro::table('votes')->incr('total', 'count');      // Swoole tables, shared by all workers
Cache::store('nitro')->put('key', $value);          // a cache store on a Swoole table
dispatch(new SendNewsletter)->onConnection('nitro'); // a queue job run by a task worker
```

The `nitro` queue connection and cache store live in the server's memory: lost when it stops. Closures sent to task
workers are serialized, and found again by their file and line - keep one closure per line.

Events (`Event::listen()` them): `WorkerStarting`, `WorkerStopping`, `RequestReceived`, `RequestHandled`,
`RequestTerminated`, `TaskReceived`, `TickReceived`, in `Nitromethane\Events`.

### Queue workers

```bash
php artisan nitro:work redis --concurrency=100
```

is `queue:work` with many jobs at once in one process. While one job waits for an HTTP call, a query or a mail server,
the others run: a worker with `--concurrency=100` does what a hundred `queue:work` processes do, in one. Each job has a
scope and connections of its own, as a request has in the server. Attempts, backoff, failed jobs, job middleware and
the queue events are Laravel's, and so are the options.

What differs from `queue:work`:

- **`--concurrency`** is how many jobs run at once: `nitro.queue.concurrency`, 10, when not given.
- **Connections:** the pools open up to one for each job, and one for taking jobs off the queue. To open fewer, size
  the pool in `pools.connections`: jobs that find all of them in use wait for one.
- **`--timeout`** is each job's own. When a job exceeds it, the worker takes no more jobs, lets the others finish and
  then ends itself, as `queue:work` does, for its supervisor to start it again.
- **`--memory`** counts the process with all its jobs. Raise it with `--concurrency`.
- **A stop** (SIGTERM, `queue:restart`, `--max-jobs`, `--max-time`) waits for the jobs that run: give the supervisor
  time for it (`stopwaitsecs`).

It handles `redis` queues, with phpredis, and `database` ones, and needs the pcntl extension. The command replaces its
process with one that boots the application for coroutines: options given to PHP itself (`php -d ...`) are not carried
over, so put them in `php.ini`. Horizon starts `queue:work` processes of its own and does not use it. Jobs that compute
gain nothing: they still share one CPU core, and one that never waits keeps the others from running.

### Deploying

A container image runs `php artisan nitro:start --host=0.0.0.0`; put a reverse proxy (or a load balancer) in front
for TLS and HTTP/2, or set `https` and the SSL settings. Cache the configuration, routes and views
(`php artisan optimize`) in the image. After a deploy that replaces the code in place, `nitro:reload`.

## Packages

Eloquent, the query builder, the cache, queues, mail, notifications, the HTTP client, Blade, validation,
authentication, authorization, sessions and broadcasting work unchanged.

Nitromethane ships integrations for the most used packages, applied when the package is installed:

| Package | Under concurrent requests |
|---|---|
| laravel/sanctum | works unchanged: each request builds its own guard |
| laravel/fortify | works unchanged: controllers are built per request |
| laravel/passport | the client repository and authorization server are per request; the resource server is shared |
| laravel/socialite | drivers (with the user they fetched) are per request |
| inertiajs/inertia-laravel | shared props, version, root view and SSR settings are per request |
| spatie/laravel-permission | the permissions team is per request; permissions load one coroutine at a time |
| spatie/laravel-activitylog | works unchanged (its state is scoped); register `beforeLogging()` callbacks at boot |
| livewire/livewire | requests that use Livewire take turns per worker, and its state is flushed after each; the rest stay concurrent. `wire:stream` is not supported |
| sentry/sentry-laravel | a Sentry hub per request, task and job; turn off its HTTP client, cache and notification tracing if they overlap |
| laravel/pulse | each request buffers and ingests its own entries |
| laravel/horizon | the dashboard works; print the CSP nonce with Vite's rather than `Horizon::cspNonce()` |
| laravel/telescope | does not record while coroutines are on: use `--no-coroutines` locally |
| barryvdh/laravel-debugbar | off while coroutines are on: use `--no-coroutines` locally |

Each integration is tested with requests that run concurrently and wait between writing and reading their state.
Details, and what each one cannot fix: [docs/integrations.md](docs/integrations.md).

An integration for your own package, or one Nitromethane does not know yet, is a class listed in
`config/nitro.php` (`integrations`): [docs/integrations.md](docs/integrations.md).

## Coming from Octane

| | Octane (Swoole) | Nitromethane |
|---|---|---|
| Requests per worker at once | 1 | many (`max_concurrent_requests`) |
| Between requests | the application is cloned or reset | each request has its own view of one container |
| Concurrency in a request | `Octane::concurrently()`, in task workers | `Co::concurrent()`, in the same worker, with the request's state |
| Database and Redis | one connection per worker | a pool per worker, one connection per coroutine |
| Configuration | `config/octane.php` | `config/nitro.php`, close to Octane's |
| Commands | `octane:start`, `octane:reload`, ... | `nitro:start`, `nitro:reload`, ... |
| Tables, ticks, cache store, tasks | yes | yes |
| Queue workers | `queue:work`, one job at a time | `nitro:work --concurrency=N` |

What carries over from an Octane-ready application: no request state in singletons, no superglobals. What is new:
statics and critical sections (above), and that a singleton warmed at boot is shared by requests *running at the same
time*, not only one after another.

`'coroutines' => false` serves one request at a time per worker, as Octane does.

## Limitations

- **Static properties** cannot be made per request. Packages that keep request state in statics need an
  integration (or a fix upstream); your own code, a change.
- **A blocking driver blocks the worker**: PostgreSQL on OpenSwoole, Memcached, `sleep()` without hooks, CPU-heavy
  work. Everything still works, but that worker serves one request at a time while it blocks.
- **Xdebug** does not support coroutines: debug with `--no-coroutines --workers=1`.
- **The `nitro` queue and cache** live in the server's memory.

## License

MIT
