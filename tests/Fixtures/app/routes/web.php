<?php

use App\Services\LeakyCounter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Nitromethane\Coroutine\Co;
use Nitromethane\Facades\Nitro;

// Every route below writes some request state, waits (so that other requests run in between), and reads it back.
// A request that reads back another request's value shows a leak.

$sleep = static fn (Request $request): float => (float) $request->query('sleep', 0.05);

Route::get('/', fn () => 'Nitromethane');

Route::get('/echo/{value}', function (Request $request, string $value) use ($sleep) {
    $before = ['route' => $value, 'query' => $request->query('q'), 'locale' => App::getLocale()];
    Co::sleep($sleep($request));

    return [
        'before' => $before,
        'after' => [
            'route' => request()->route('value'),
            'query' => request()->query('q'),
            'facade' => \Illuminate\Support\Facades\Request::query('q'),
            'current_route' => Route::current()?->parameter('value'),
            'locale' => App::getLocale(),
        ],
    ];
})->name('echo');

Route::get('/locale/{locale}', function (Request $request, string $locale) use ($sleep) {
    App::setLocale($locale);
    config(['app.request_marker' => $locale]);
    Co::sleep($sleep($request));

    return ['locale' => App::getLocale(), 'marker' => config('app.request_marker'), 'translator' => app('translator')->getLocale()];
});

Route::get('/user', function (Request $request) use ($sleep) {
    $before = Auth::id();
    Co::sleep($sleep($request));

    return ['before' => $before, 'id' => Auth::id(), 'user' => $request->user()?->getAuthIdentifier(), 'facade' => Auth::user()?->getAuthIdentifier()];
})->middleware('auth');

Route::get('/view/{name}', function (Request $request, string $name) use ($sleep) {
    View::share('shared', $name);

    return view('page', ['name' => $name, 'sleep' => $sleep($request)]);
});

Route::get('/cookie/{value}', function (Request $request, string $value) use ($sleep) {
    Cookie::queue('flavour', $value, 10);
    Co::sleep($sleep($request));

    return response('cookie ' . $value);
});

Route::get('/{locale}/localized', fn () => url()->current())->name('localized');

Route::get('/url-defaults/{locale}', function (Request $request, string $locale) use ($sleep) {
    URL::defaults(['locale' => $locale]);
    Co::sleep($sleep($request));

    return ['url' => route('localized'), 'current' => url()->current()];
});

Route::get('/log-context/{value}', function (Request $request, string $value) use ($sleep) {
    Log::withContext(['value' => $value]);
    Co::sleep($sleep($request));

    return ['context' => (fn () => $this->context)->call(Log::driver())];
});

Route::get('/vite-nonce/{value}', function (Request $request, string $value) use ($sleep) {
    Vite::useCspNonce($value);
    Co::sleep($sleep($request));

    return ['nonce' => Vite::cspNonce()];
});

Route::get('/concurrent', function (Request $request) {
    $started = microtime(true);
    $results = Co::concurrent([
        'query' => function () {
            Co::sleep(0.1);

            return request()->query('q');
        },
        'user' => function () {
            Co::sleep(0.1);

            return Auth::id();
        },
        'concurrency' => fn () => Concurrency::run([fn () => request()->query('q'), fn () => Auth::id()]),
    ]);

    return [...$results, 'seconds' => round(microtime(true) - $started, 3)];
})->middleware('auth');

Route::get('/leak/{user}', function (Request $request, string $user, LeakyCounter $counter) use ($sleep) {
    $counter->count++;
    $counter->lastUser = $user;
    LeakyCounter::$requests++;
    Co::sleep($sleep($request));

    return ['user' => $counter->lastUser];
});

Route::get('/db/transaction/{value}', function (Request $request, string $value) use ($sleep) {
    $connection = DB::connection($request->query('connection'));
    $levels = [];

    $connection->beginTransaction();
    $levels['began'] = $connection->transactionLevel();
    Co::sleep($sleep($request));
    $levels['after_sleep'] = $connection->transactionLevel();
    $connection->rollBack();
    $levels['rolled_back'] = $connection->transactionLevel();

    return $levels;
});

Route::get('/mysql/sleep', function (Request $request) {
    $started = microtime(true);
    $row = DB::connection('mysql')->selectOne('select connection_id() as id, sleep(?) as slept', [(float) $request->query('seconds', 0.2)]);

    return ['connection' => $row->id, 'seconds' => round(microtime(true) - $started, 3)];
});

Route::get('/mysql/concurrent', function () {
    $started = microtime(true);
    $ids = Co::concurrent([
        fn () => DB::connection('mysql')->selectOne('select connection_id() as id, sleep(0.2) as s')->id,
        fn () => DB::connection('mysql')->selectOne('select connection_id() as id, sleep(0.2) as s')->id,
        fn () => DB::connection('mysql')->selectOne('select connection_id() as id, sleep(0.2) as s')->id,
    ]);

    return ['connections' => $ids, 'seconds' => round(microtime(true) - $started, 3)];
});

Route::get('/redis/{value}', function (Request $request, string $value) use ($sleep) {
    $key = 'nitro:' . $request->query('key', 'shared');
    Redis::set($key . ':' . $value, $value);
    Co::sleep($sleep($request));
    $read = Redis::get($key . ':' . $value);
    $pipelined = Redis::pipeline(function ($pipe) use ($key, $value) {
        $pipe->set($key . ':p:' . $value, $value);
        $pipe->get($key . ':p:' . $value);
    });

    return ['read' => $read, 'pipelined' => $pipelined[1] ?? null];
});

Route::get('/stream', function () {
    return response()->stream(function () {
        foreach (['one', 'two', 'three'] as $chunk) {
            echo $chunk . "\n";
            flush();
            Co::sleep(0.01);
        }
    }, 200, ['Content-Type' => 'text/plain']);
});

Route::get('/download', fn () => response()->download(base_path('public/app.css'), 'styles.css'));

Route::match(['post', 'put'], '/echo-body', fn (Request $request) => [
    'method' => $request->method(),
    'input' => $request->all(),
    'json' => $request->isJson(),
    'cookie' => $request->cookie('plain'),
    'files' => array_map(fn ($file) => ['name' => $file->getClientOriginalName(), 'size' => $file->getSize(), 'valid' => $file->isValid()], $request->allFiles()),
])->withoutMiddleware(array_filter([
    // Laravel 13's CSRF middleware, and Laravel 12's
    \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
    \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
], 'class_exists'));

Route::get('/tasks', function () {
    return [
        'worker' => getmypid(),
        // one closure per line: a serialized closure is found by its file and line
        'tasks' => Nitro::tasks()->run([
            'a' => fn () => getmypid(),
            'b' => fn () => 21 * 2,
        ]),
    ];
});

Route::get('/queue/{value}', function (string $value) {
    dispatch(function () use ($value) {
        Cache::store('nitro')->put('queued', $value);
    })->onConnection('nitro');

    return 'queued';
});

Route::get('/cache/{key}', fn (string $key) => ['value' => Cache::store('nitro')->get($key)]);

Route::get('/table', function () {
    $table = Nitro::table('votes');
    $table->incr('total', 'count');

    return ['count' => $table->get('total', 'count')];
});

Route::get('/eloquent/{title}', function (Request $request, string $title) use ($sleep) {
    $post = \Illuminate\Support\Facades\DB::transaction(function () use ($title, $request, $sleep) {
        $post = \App\Models\Post::create(['title' => $title]);
        $post->comments()->create(['body' => 'first on ' . $title]);
        Co::sleep($sleep($request));
        $post->comments()->create(['body' => 'second on ' . $title]);

        return $post;
    });

    Co::sleep($sleep($request));
    $fresh = \App\Models\Post::query()->latest('id')->get();

    return [
        'user' => Auth::id(),
        'post_user' => $post->user_id,
        // lazily loaded after waiting, on whichever connection the coroutine has now
        'comments' => $fresh->first()->comments->pluck('body')->all(),
        'visible_titles' => $fresh->pluck('title')->unique()->values()->all(),
    ];
})->middleware('auth');

Route::get('/inertia/{name}', function (Request $request, string $name) use ($sleep) {
    \Inertia\Inertia::share('user', $name);
    \Inertia\Inertia::share('flash', fn () => 'flash for ' . $name);
    Co::sleep($sleep($request));

    return \Inertia\Inertia::render('Profile', ['name' => $name]);
});

Route::get('/permission/{team}', function (Request $request, string $team) use ($sleep) {
    setPermissionsTeamId((int) $team);
    Co::sleep($sleep($request));

    return ['team' => getPermissionsTeamId(), 'registrar' => app(\Spatie\Permission\PermissionRegistrar::class)->getPermissionsTeamId()];
});

Route::get('/socialite/{scope}', function (Request $request, string $scope) use ($sleep) {
    $driver = \Laravel\Socialite\Facades\Socialite::driver('github')->scopes([$scope]);
    Co::sleep($sleep($request));

    return ['scopes' => \Laravel\Socialite\Facades\Socialite::driver('github')->getScopes()];
});

Route::get('/livewire/{name}', fn (Request $request, string $name) => view('livewire-page', ['name' => $name, 'sleep' => $sleep($request)]));

Route::get('/sentry/{user}', function (Request $request, string $user) use ($sleep) {
    \Sentry\configureScope(fn (\Sentry\State\Scope $scope) => $scope->setUser(['id' => $user]));
    Co::sleep($sleep($request));
    $seen = null;
    \Sentry\configureScope(function (\Sentry\State\Scope $scope) use (&$seen) {
        $seen = $scope->getUser()?->getId();
    });

    return ['user' => $seen];
});

Route::get('/binds-at-runtime', function () {
    // shared by every request: a binding added while serving is a leak
    app()->bind('bound.while.serving', fn () => new \stdClass());

    return 'bound';
});
