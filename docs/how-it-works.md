# How it works

## The problem

A Laravel application is written for one request per process. PHP-FPM gives it that: a fresh process state for every
request. Octane keeps the application between requests but still serves one request at a time per worker, cloning the
container (or resetting what a request changed) in between.

With coroutines a worker serves many requests at once. Request A queries the database; while it waits, the worker runs
request B; when A's result arrives, A continues. Everything one process holds - the container, its singletons, static
properties - is seen by A and B at the same time. Nothing can be reset between them, because there is no "between".

The design question is which state is shared and which is per request. Cloning the whole application for each request
works but costs memory and time on every request. Nitromethane shares one container, and keeps what each request
changes apart.

## Scopes

Every request runs in a *scope* (`Nitromethane\Coroutine\Scope`), found from the running coroutine
(`Nitromethane\Coroutine\Context::current()`). A coroutine started inside a request - by `Co::concurrent()`,
`Co::go()` or a plain `go()` - runs in a child scope of the request's. Code outside any scope (booting the worker, a
timer, artisan) has none.

A scope holds the values of *coroutine-local properties*: properties of shared objects whose value differs per
request. An object with coroutine-local properties has them unset, so that every access - read, write, write into an
array the property holds, `isset()`, `unset()`, passing it by reference - goes to the object's magic methods
(`Nitromethane\State\CoroutineLocalState`), which find the current scope's copy. Outside a scope they read and write
the *base*: the value the property had when the worker booted.

The first access in a scope copies the base value in. Arrays are copied by PHP only when written, so a request that
only reads costs a reference. A property is either

- *inheriting* (the default): a child scope starts from its parent's value. The container's instances, the router's
  current route, the locale: a coroutine a request starts sees the request's.
- *isolated*: every scope starts from the object's sealed state. A connection's PDO, its transaction level, a Redis
  client: two coroutines can never share them.

## The container

`Nitromethane\Foundation\Application` is Laravel's application with the container state a request writes as it is
served coroutine-local: the instances, the build stack, rebinding callbacks and terminating callbacks. A request that
resolves a singleton keeps it; a constructor that waits on I/O while another request resolves something does not mix
up their build stacks.

The rest - bindings, aliases, extenders, contextual bindings, resolving callbacks, providers - is registered while the
worker boots, read by every resolution, and stays plain shared properties: the container is the most used object of a
request, and every access to a coroutine-local property goes through a magic method. A request that binds a service,
adds an alias or a resolving callback while serving changes them for every request; the leak detector reports it.

What the worker resolved while booting is the base, and shared. That is where the speed comes from: the router, the
configuration, the database manager, the cache manager, the view finder are resolved once per worker.

## Shared services with request state

Some services are shared but hold a request's state. `Nitromethane\Runtime\CoroutineState` lists them, with the
properties that hold it. As the container builds such a service, it is copied into a generated subclass whose listed
properties are coroutine-local (`Nitromethane\State\CoroutineLocal`). Closures it bound to itself, and references to
itself (the view factory shares itself with every view), point to the copy.

| Service | Per request |
|---|---|
| config | every item: `config([...])` and `App::setLocale()` at runtime |
| router | the current route and request; each request gets a copy of the route it matched |
| url | the request, cached root and scheme, `URL::defaults()`, forced root and scheme |
| translator | the locale |
| view | shared data, sections, stacks, components, loops, render count |
| blade.compiler | compiling: one view at a time per worker |
| auth | the guards (and the users they hold), the user resolver |
| session | the session stores |
| cookie | queued cookies |
| events | `Event::defer()` |
| log | `Log::withContext()`, `Log::shareContext()` |
| mail.manager, filesystem | mailers and disks: each coroutine's own, over pooled connections and clients (below) |
| db.transactions | open transactions and `DB::afterCommit()` callbacks |
| redis | connections keep a client per coroutine |
| HTTP client | nothing more: its connections are kept from one request to the next (below) |
| Vite | the CSP nonce, preloaded assets, entry points |
| HTTP kernel | when the request started |

Services that belong to a single request entirely - the request, the session store, the redirector - are forgotten
after the worker boots, so that each request resolves its own. So are Laravel's `scoped()` services.

## Facades

`Facade::$resolvedInstance` is one static array for the whole process. Nitromethane replaces it with a cache that
keeps a facade root for everyone only when the container shares it with every request; anything else is cached for
the request that resolved it.

## Connections

Database connections are built by Laravel's connection factory as usual, from a generated subclass
(`Nitromethane\Database\ConnectionResolvers`) whose PDO, read PDO, transaction level, query log and similar are
coroutine-local and isolated. The connection object is shared - so a cache store or a queue that holds it is safe -
and each coroutine that queries borrows a PDO from the worker's pool (`Nitromethane\Pool\Pool`) and gives it back when
its scope closes.

phpredis connections keep their client per coroutine the same way, borrowed from a pool and made by the connection's
own connector. It is borrowed before the property is read, not in `__get()`: borrowing waits, and while one coroutine
waits in there, PHP's guard against recursion makes the property undefined for the others.

Laravel's HTTP client opens a connection for every call and closes it. In a worker that makes many calls a second the
closed ones add up: each keeps its port for a minute, the kernel searches ever longer for a free one, and in the end
there is none. So `Http::get()` and the others take a connection an earlier call to the same scheme, host and port left
open (`Nitromethane\HttpClient\KeptConnections`), which also saves the TLS handshake. One call uses it at a time, and a
call never waits for one: it opens another. Unused ones are closed after `http_client.idle_timeout` seconds, at the
next call the worker makes. Calls with a client certificate or curl options of their own, `Http::pool()` and
`Http::async()` open their own connections, and so do Guzzle clients the application makes itself.

Mail and cloud disks are pooled too. A request's mailer sends through a transport borrowed from the worker's pool for
as long as the sending takes (`Nitromethane\Mail\PooledTransport`), so one SMTP connection serves many requests; a
transport that failed to send is dropped. An S3, FTP or SFTP disk is borrowed by the request that first uses it and
given back when it ends. Each pool belongs to one configuration, so a mailer or disk configured per tenant never gets
another tenant's client. Past 32 configurations of one name, further ones are not pooled. What one request sets on a
pooled disk at runtime (`buildTemporaryUrlsUsing()`) the next one finds there: set such things while booting, or take
the driver out of `pools.disk_drivers`.

## The worker's life

1. The server's master process loads the autoloader and nothing else, then forks the workers.
2. Each worker requires `bootstrap/app.php`, registers how services are made coroutine-safe
   (`CoroutineRuntime::install()`), bootstraps the HTTP kernel, loads every deferred provider, resolves the warmed
   services, forgets the per-request ones and seals the isolated state (`CoroutineRuntime::seal()`).
3. Each request: a scope, Laravel's request made from the server's (no superglobals), the kernel, the response sent
   (files with `sendfile`, streams chunk by chunk), the kernel terminated, the scope closed - connections go back to
   the pools.
4. After `max_requests` requests, or on `nitro:reload`, the worker finishes its requests and a new one replaces it.

## The queue worker's life

1. `nitro:work` runs in artisan, whose application is already booted, too late to make its services coroutine-safe. The
   command replaces its process (`pcntl_exec()`, so the pid stays) with `bin/nitro-worker`, which boots the application
   as above, with the console kernel, and runs the command again.
2. One coroutine takes jobs off the queue. It takes one only when fewer than `--concurrency` run, so that no job is
   reserved before it can start.
3. Each job runs in a coroutine and a scope of its own, through Laravel's `Worker::process()`; the scope closes and its
   connections go back to the pools.
4. Told to stop, the worker takes no more jobs and ends when those it runs are done.

Timeouts are timers, which run while the process waits for something. For a job that computes and never waits there is
an alarm signal behind them: it ends the process when nothing else has run for longer than its jobs may take.

## What it costs

Every access to a coroutine-local property goes through a magic method: a few hundred nanoseconds. On the
framework benchmarks' query-builder endpoint, Nitromethane's own code - scopes, the container's instances, pools - is
about a tenth of a request's CPU. Against that: no bootstrap per request (tens of
milliseconds on PHP-FPM), and requests that wait on I/O no longer hold a worker.
