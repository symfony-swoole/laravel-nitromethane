<?php

declare(strict_types=1);

namespace Nitromethane\Testing;

use Closure;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application as LaravelApplication;
use Nitromethane\Coroutine\Context;
use Nitromethane\Runtime\CoroutineRuntime;

/**
 * For an application's own test case: the application is booted as a server's worker boots it, and concurrently()
 * runs Laravel's test requests at the same time, each in a scope of its own.
 *
 *     use WithCoroutines;
 *
 *     public function test_users_do_not_see_each_other(): void
 *     {
 *         [$first, $second] = $this->concurrently([
 *             fn() => $this->actingAs($alice)->get('/profile'),
 *             fn() => $this->actingAs($bob)->get('/profile'),
 *         ]);
 *
 *         $first->assertSee('Alice')->assertDontSee('Bob');
 *         $second->assertSee('Bob')->assertDontSee('Alice');
 *     }
 *
 * actingAs(), withHeaders() and the rest change the test case itself: call them inside the callbacks, as above, and
 * prefer passing everything a request needs with it.
 *
 * @mixin \Illuminate\Foundation\Testing\TestCase
 */
trait WithCoroutines
{
    public function createApplication(): LaravelApplication
    {
        $app = require $this->nitroBootstrapFile();
        $runtime = new CoroutineRuntime();
        $runtime->install($app);
        $app->make(Kernel::class)->bootstrap();
        $runtime->seal($app);

        return $app;
    }

    /**
     * @template T
     * @param array<array-key, Closure(): T> $callbacks
     * @return array<array-key, T>
     */
    protected function concurrently(array $callbacks): array
    {
        if (\Nitromethane\Coroutine\Engine::detect() === null) {
            $this->markTestSkipped('Concurrent requests need the OpenSwoole or the Swoole extension.');
        }

        return ConcurrentRequests::concurrently(array_map(
            fn(Closure $callback): Closure => function () use ($callback) {
                // the test case's own state (headers, cookies, the acting user's guard) is per callback
                $test = clone $this;

                return Closure::bind($callback, $test, static::class)();
            },
            $callbacks,
        ));
    }

    protected function nitroBootstrapFile(): string
    {
        return LaravelApplication::inferBasePath() . '/bootstrap/app.php';
    }

    protected function tearDownWithCoroutines(): void
    {
        Context::reset();
    }
}
