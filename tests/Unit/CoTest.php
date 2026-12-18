<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Unit;

use Nitromethane\Coroutine\Co;
use Nitromethane\Coroutine\Context;
use Nitromethane\Coroutine\Engine;
use Nitromethane\Coroutine\Exception\ConcurrentTimeout;
use Nitromethane\Coroutine\Mutex;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CoTest extends TestCase
{
    protected function setUp(): void
    {
        if (Engine::detect() === null) {
            self::markTestSkipped('Neither OpenSwoole nor Swoole is loaded.');
        }
    }

    protected function tearDown(): void
    {
        Context::reset();
    }

    public function test_concurrent_runs_the_callbacks_at_the_same_time_and_keeps_their_keys(): void
    {
        $this->inCoroutine(function (): void {
            $started = microtime(true);
            $results = Co::concurrent([
                'slow' => function () { Co::sleep(0.1); return 'slow'; },
                'fast' => function () { Co::sleep(0.05); return 'fast'; },
            ]);

            self::assertSame(['slow' => 'slow', 'fast' => 'fast'], $results);
            self::assertLessThan(0.15, microtime(true) - $started);
        });
    }

    public function test_concurrent_callbacks_run_in_child_scopes_of_the_current_one(): void
    {
        $this->inCoroutine(function (): void {
            Context::run(function ($scope): void {
                $parents = Co::concurrent([fn () => Context::current()?->parent, fn () => Context::current()?->parent]);

                self::assertSame([$scope, $scope], $parents);
            });
        });
    }

    public function test_concurrent_throws_the_first_exception_after_every_callback_ran(): void
    {
        $this->inCoroutine(function (): void {
            $ran = [];

            try {
                Co::concurrent([
                    function () use (&$ran) { Co::sleep(0.02); $ran[] = 'a'; throw new RuntimeException('a failed'); },
                    function () use (&$ran) { Co::sleep(0.05); $ran[] = 'b'; },
                ]);
                self::fail('No exception.');
            } catch (RuntimeException $exception) {
                self::assertSame('a failed', $exception->getMessage());
            }

            self::assertSame(['a', 'b'], $ran);
        });
    }

    public function test_concurrent_gives_up_after_the_timeout(): void
    {
        $this->inCoroutine(function (): void {
            $this->expectException(ConcurrentTimeout::class);

            Co::concurrent([fn () => Co::sleep(0.5)], 0.05);
        });
    }

    public function test_a_plain_go_inside_a_scope_gets_a_child_scope_that_closes_when_it_ends(): void
    {
        $this->inCoroutine(function (): void {
            Context::run(function ($scope): void {
                $child = null;
                $closed = false;
                go(function () use (&$child, &$closed): void {
                    $child = Context::current();
                    $child?->defer(function () use (&$closed): void { $closed = true; });
                });
                Co::sleep(0.01);

                self::assertNotNull($child);
                self::assertSame($scope, $child->parent);
                self::assertTrue($closed);
            });
        });
    }

    public function test_a_mutex_lets_one_coroutine_in_at_a_time_and_is_reentrant(): void
    {
        $this->inCoroutine(function (): void {
            $mutex = new Mutex();
            $inside = 0;
            $most = 0;

            Co::concurrent(array_fill(0, 3, function () use ($mutex, &$inside, &$most): void {
                $mutex->run(function () use ($mutex, &$inside, &$most): void {
                    $mutex->run(function () use (&$inside, &$most): void {
                        $most = max($most, ++$inside);
                        Co::sleep(0.01);
                        $inside--;
                    });
                });
            }));

            self::assertSame(1, $most);
            self::assertFalse($mutex->isHeld());
        });
    }

    public function test_without_coroutines_the_callbacks_run_one_after_the_other(): void
    {
        self::assertSame([1, 2], Co::concurrent([fn () => 1, fn () => 2]));
    }

    private function inCoroutine(\Closure $test): void
    {
        $failure = null;
        \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        Engine::require()->run(function () use ($test, &$failure): void {
            try {
                $test();
            } catch (\Throwable $exception) {
                $failure = $exception;
            }
        });
        \Swoole\Runtime::enableCoroutine(0);

        if ($failure !== null) {
            throw $failure;
        }
    }
}
