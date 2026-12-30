<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Server
    |--------------------------------------------------------------------------
    |
    | The engine is detected: OpenSwoole when its extension is loaded, Swoole
    | otherwise. Every key of "settings" is handed to the server's set() as is,
    | after the ones Nitromethane sets itself - see the OpenSwoole and Swoole
    | documentation for the full list.
    |
    */

    'host' => env('NITRO_HOST', '127.0.0.1'),

    'port' => (int) env('NITRO_PORT', 8000),

    // "process": reactor threads hand requests to the workers; "base": each worker accepts its own
    'mode' => env('NITRO_MODE', 'process'),

    // 0: one worker per CPU core
    'workers' => (int) env('NITRO_WORKERS', 0),

    // workers running Nitro::task(), the "nitro" queue connection and ticks; 0 turns them off
    'task_workers' => (int) env('NITRO_TASK_WORKERS', 0),

    // a worker exits and is replaced after this many requests; 0 never
    'max_requests' => (int) env('NITRO_MAX_REQUESTS', 10000),

    // seconds a worker being reloaded or stopped is given to finish the requests it serves
    'max_wait_time' => (int) env('NITRO_MAX_WAIT_TIME', 30),

    'https' => (bool) env('NITRO_HTTPS', false),

    'settings' => [
        // 'package_max_length' => 10 * 1024 * 1024,
        // 'ssl_cert_file' => ..., 'ssl_key_file' => ...,
        // 'open_http2_protocol' => true,
    ],

    'pid_file' => storage_path('logs/nitro-server.pid'),

    'log_file' => storage_path('logs/nitro-server.log'),

    /*
    |--------------------------------------------------------------------------
    | Coroutines
    |--------------------------------------------------------------------------
    |
    | With coroutines on, a worker serves another request while one waits on
    | the database, Redis or an HTTP call. Each request keeps its own state:
    | everything the container resolves for it, and the request state of
    | Laravel's shared services (see "state"). Turn them off to run one
    | request at a time per worker, as Octane does.
    |
    */

    'coroutines' => (bool) env('NITRO_COROUTINES', true),

    // requests one worker serves at the same time; more wait for a free slot
    'max_concurrent_requests' => (int) env('NITRO_MAX_CONCURRENT_REQUESTS', 64),

    // coroutines one worker may run at once, the requests' and those they start
    'max_coroutines' => (int) env('NITRO_MAX_COROUTINES', 100000),

    // the blocking functions made to yield: null is all of them (SWOOLE_HOOK_ALL)
    'hook_flags' => null,

    /*
    |--------------------------------------------------------------------------
    | Sandbox
    |--------------------------------------------------------------------------
    |
    | "shared": services resolved while the worker boots are shared by every
    | request, and only what a request resolves or changes is its own. Fast.
    |
    | "isolated": only the services in shared_in_isolation (and Laravel's
    | infrastructure: config, router, events, database and cache managers) are
    | shared; every other singleton is resolved by each request for itself.
    | For applications with packages that keep request state in singletons
    | nobody has checked yet. Slower.
    |
    */

    'sandbox' => env('NITRO_SANDBOX', 'shared'),

    'shared_in_isolation' => [],

    'state' => [
        // shared services whose properties hold a request's state, made coroutine-local:
        // 'service-id' => ['properties' => [...], 'isolated' => [...], 'reset' => [...], 'traits' => [...]]
        // false removes one of Nitromethane's own
        'services' => [],

        // services resolved while the worker boots that belong to one request: forgotten once it booted
        'flush' => [],

        // services to resolve while the worker boots, shared by every request from then on
        'warm' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Integrations
    |--------------------------------------------------------------------------
    |
    | What packages need to serve concurrent requests. Nitromethane's own
    | apply to the packages installed (Integrations::defaults()); list
    | integrations of your own here, and turn off one of Nitromethane's in
    | disabled_integrations.
    |
    */

    'integrations' => [],

    'disabled_integrations' => [],

    /*
    |--------------------------------------------------------------------------
    | Connection pools
    |--------------------------------------------------------------------------
    |
    | Each coroutine that queries borrows a PDO (and a phpredis client) from
    | the worker's pool and gives it back when it ends. "size" caps the open
    | connections per worker and pool: workers × size is what the database
    | sees. Pools are named "database.<connection>.<write|read>" and
    | "redis.<connection>"; "database.mysql" sizes both of a connection's.
    | "mail.<mailer>" caps how many messages are sent at once, "filesystem.<disk>"
    | how many requests use that disk at once.
    |
    */

    'pools' => [
        'defaults' => [
            'size' => (int) env('NITRO_POOL_SIZE', 10),
            'wait_timeout' => 3.0,
            'idle_timeout' => 60.0,
        ],
        'connections' => [
            // 'database.mysql' => ['size' => 20],
            // 'redis.default' => ['size' => 20],
            // 'mail.smtp' => ['size' => 5],
            // 'filesystem.s3' => ['size' => 50],
        ],
        // mail transports whose connections the worker keeps, and disk drivers
        // whose disks requests borrow instead of building their own
        'mail_transports' => ['smtp', 'ses', 'ses-v2', 'mailgun', 'postmark', 'resend'],
        'disk_drivers' => ['s3', 'ftp', 'sftp'],
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP client
    |--------------------------------------------------------------------------
    |
    | Http::get() and the others use a connection an earlier call to the same
    | host left open, rather than open one each. One no call has used for
    | "idle_timeout" seconds is closed, and so is the oldest when a worker
    | keeps more than "max_idle". Calls with a client certificate or curl
    | options of their own, Http::pool() and Http::async() open their own.
    |
    */

    'http_client' => [
        'keep_alive' => (bool) env('NITRO_HTTP_KEEP_ALIVE', true),
        'idle_timeout' => 15.0,
        'max_idle' => 1000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue workers
    |--------------------------------------------------------------------------
    |
    | nitro:work handles "concurrency" jobs at once, unless --concurrency says
    | otherwise. Each may need a connection of its own, so the pools not sized
    | in pools.connections hold one for every job and one for taking jobs off
    | the queue. Size a pool there to open fewer: a job that finds all of them
    | in use waits, for up to wait_timeout seconds.
    |
    */

    'queue' => [
        'concurrency' => (int) env('NITRO_QUEUE_CONCURRENCY', 10),
        'wait_timeout' => 60.0,
    ],

    // registers the "coroutine" driver of Laravel's Concurrency facade, and makes it the default while serving
    'concurrency_driver' => true,

    /*
    |--------------------------------------------------------------------------
    | Leak detection
    |--------------------------------------------------------------------------
    |
    | Compares the shared services and the static properties of the classes
    | below before and after every request, and logs what a request changed
    | in state every other request shares. For development and staging: it
    | costs a lot.
    |
    */

    'leak_detection' => [
        'enabled' => (bool) env('NITRO_LEAK_DETECTION', false),
        // namespaces whose classes' static properties are watched
        'namespaces' => ['App\\'],
        // "Class::property" or "service-id::property" known to change by design
        'ignore' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Static files
    |--------------------------------------------------------------------------
    */

    'static_files' => [
        'enabled' => (bool) env('NITRO_STATIC_FILES', true),
        'root' => public_path(),
        'mime_types' => [
            // 'webmanifest' => 'application/manifest+json',
        ],
        'headers' => [
            // 'Cache-Control' => 'public, max-age=3600',
        ],
    ],

    'access_log' => [
        'enabled' => (bool) env('NITRO_ACCESS_LOG', false),
        // apache's mod_log_config placeholders: %h %t %r %>s %b %D (microseconds) %{Header}i
        'format' => '%h "%r" %>s %b %Dus',
    ],

    /*
    |--------------------------------------------------------------------------
    | Watching
    |--------------------------------------------------------------------------
    |
    | nitro:start --watch reloads the workers when one of these changes.
    |
    */

    'watch' => [
        'app',
        'bootstrap',
        'config',
        'database',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        '.env',
    ],

    /*
    |--------------------------------------------------------------------------
    | Events
    |--------------------------------------------------------------------------
    |
    | The server dispatches Nitromethane\Events\WorkerStarting, WorkerStopping,
    | RequestReceived, RequestHandled, RequestTerminated, TaskReceived and
    | TickReceived through Laravel's event dispatcher: Event::listen() them.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Tables
    |--------------------------------------------------------------------------
    |
    | Swoole tables, in memory every worker shares: Nitro::table('name').
    | "name:rows" => [column => "type:size"], types string, int and float.
    |
    */

    'tables' => [
        // 'example:1000' => ['name' => 'string:1000', 'votes' => 'int'],
    ],

    // rows of the table behind the "nitro" cache store; 0 turns it off
    'cache' => [
        'rows' => (int) env('NITRO_CACHE_ROWS', 1000),
        'bytes' => (int) env('NITRO_CACHE_BYTES', 10000),
    ],

];
