<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Unit;

use Nitromethane\Coroutine\Engine;
use Nitromethane\Pool\Exception\PoolExhausted;
use Nitromethane\Pool\Pool;
use PHPUnit\Framework\TestCase;

final class PoolTest extends TestCase
{
    protected function setUp(): void
    {
        if (Engine::detect() === null) {
            self::markTestSkipped('Neither OpenSwoole nor Swoole is loaded.');
        }
    }

    public function test_a_released_connection_is_handed_out_again(): void
    {
        $this->inScheduler(function (): void {
            $made = 0;
            $pool = new Pool('test', 2);
            $first = $pool->borrow(function () use (&$made) { return new \stdClass(); });
            $pool->release($first);

            self::assertSame($first, $pool->borrow(fn () => new \stdClass()));
            self::assertSame(['name' => 'test', 'size' => 2, 'open' => 1, 'borrowed' => 1, 'idle' => 0], $pool->stats());
        });
    }

    public function test_an_idle_connection_past_the_idle_timeout_is_dropped(): void
    {
        $this->inScheduler(function (): void {
            $pool = new Pool('test', 2, idleTimeout: 0.01);
            $first = $pool->borrow(fn () => new \stdClass());
            $pool->release($first);
            usleep(20_000);

            self::assertNotSame($first, $pool->borrow(fn () => new \stdClass()));
            self::assertSame(1, $pool->stats()['open']);
        });
    }

    public function test_a_full_pool_makes_the_next_borrower_wait_and_then_gives_up(): void
    {
        $this->inScheduler(function (): void {
            $pool = new Pool('test', 1, waitTimeout: 0.05);
            $pool->borrow(fn () => new \stdClass());

            $this->expectException(PoolExhausted::class);
            $pool->borrow(fn () => new \stdClass());
        });
    }

    public function test_a_discarded_connection_frees_its_place(): void
    {
        $this->inScheduler(function (): void {
            $pool = new Pool('test', 1, waitTimeout: 0.05);
            $pool->borrow(fn () => new \stdClass());
            $pool->discard();

            self::assertInstanceOf(\stdClass::class, $pool->borrow(fn () => new \stdClass()));
        });
    }

    public function test_a_discarded_connection_lets_a_waiting_coroutine_open_its_own(): void
    {
        if (Engine::detect() === null) {
            self::markTestSkipped('Neither OpenSwoole nor Swoole is loaded.');
        }

        Engine::require()->run(static function (): void {
            $pool = new Pool('test', 1, waitTimeout: 1.0);
            $pool->borrow(static fn(): string => 'first');
            $got = null;
            \Swoole\Coroutine::create(static function () use ($pool, &$got): void {
                $got = $pool->borrow(static fn(): string => 'second');
            });

            $pool->discard();
            \Nitromethane\Coroutine\Co::sleep(0.01);

            self::assertSame('second', $got);
            self::assertSame(1, $pool->stats()['open']);
        });
    }

    public function test_without_coroutines_a_released_connection_is_handed_out_again(): void
    {
        $pool = new Pool('test', 1);
        $first = $pool->borrow(fn () => new \stdClass());
        $pool->release($first);

        self::assertSame($first, $pool->borrow(fn () => new \stdClass()));
        self::assertSame(1, $pool->stats()['open']);
    }

    public function test_a_coroutine_waiting_for_a_connection_gets_the_one_given_back(): void
    {
        $this->inScheduler(function (): void {
            $pool = new Pool('test', 1, waitTimeout: 1.0);
            $first = $pool->borrow(fn () => new \stdClass());
            $got = null;

            \Swoole\Coroutine::create(function () use ($pool, &$got): void {
                $got = $pool->borrow(fn () => new \stdClass());
            });
            \Nitromethane\Coroutine\Co::sleep(0.01);
            $pool->release($first);
            \Nitromethane\Coroutine\Co::sleep(0.01);

            self::assertSame($first, $got);
            self::assertSame(['name' => 'test', 'size' => 1, 'open' => 1, 'borrowed' => 1, 'idle' => 0], $pool->stats());
        });
    }

    private function inScheduler(\Closure $test): void
    {
        $failure = null;
        Engine::require()->run(function () use ($test, &$failure): void {
            try {
                $test();
            } catch (\Throwable $exception) {
                $failure = $exception;
            }
        });

        if ($failure !== null) {
            throw $failure;
        }
    }
}
