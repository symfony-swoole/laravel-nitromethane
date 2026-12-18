<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Unit;

use LogicException;
use Nitromethane\Coroutine\Context;
use Nitromethane\Coroutine\Scope;
use Nitromethane\State\CoroutineLocal;
use Nitromethane\State\CoroutineLocalObject;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixtures.php';

final class CoroutineLocalTest extends TestCase
{
    protected function tearDown(): void
    {
        Context::reset();
    }

    public function test_writes_in_a_scope_stay_in_it_and_the_base_keeps_its_values(): void
    {
        $counter = new Counter();
        $counter->push('boot');
        $counter = CoroutineLocal::upgrade($counter, ['items', 'name']);

        Context::run(function () use ($counter): void {
            $counter->push('a');
            $counter->name('alice');
            self::assertSame(['boot', 'a'], $counter->items());
            self::assertSame('a', $counter->pop());
            self::assertSame('alice', $counter->name());
        });

        Context::run(function () use ($counter): void {
            self::assertSame(['boot'], $counter->items(), 'A new scope starts from the base.');
            self::assertNull($counter->name());
            $counter->reset();
            self::assertSame([], $counter->items());
        });

        self::assertSame(['boot'], $counter->items());
        self::assertNull($counter->name());
    }

    public function test_outside_a_scope_writes_go_to_the_base(): void
    {
        $counter = CoroutineLocal::upgrade(new Counter(), ['items']);
        $counter->push('x');

        self::assertSame(['x'], $counter->nitroBaseState()['items']);
    }

    public function test_isset_and_unset_work_on_coroutine_local_properties(): void
    {
        $counter = CoroutineLocal::upgrade(new Counter(), ['name']);

        Context::run(function () use ($counter): void {
            self::assertFalse($counter->hasName());
            $counter->name('bob');
            self::assertTrue($counter->hasName());
            $counter->forgetName();
            self::assertFalse($counter->hasName());
        });
    }

    public function test_a_child_scope_inherits_its_parents_values_and_writes_its_own(): void
    {
        $counter = CoroutineLocal::upgrade(new Counter(), ['items']);

        Context::run(function (Scope $parent) use ($counter): void {
            $counter->push('parent');

            Context::run(function () use ($counter): void {
                self::assertSame(['parent'], $counter->items());
                $counter->push('child');
                self::assertSame(['parent', 'child'], $counter->items());
            }, $parent);

            self::assertSame(['parent'], $counter->items());
        });
    }

    public function test_an_isolated_property_starts_from_the_sealed_state_in_every_scope(): void
    {
        $counter = CoroutineLocal::upgrade(new Counter(), ['items'], ['items']);
        $counter->push('boot');
        $counter->nitroSeal();
        $counter->push('after seal');

        Context::run(function (Scope $parent) use ($counter): void {
            self::assertSame(['boot'], $counter->items());
            $counter->push('parent');

            Context::run(function () use ($counter): void {
                self::assertSame(['boot'], $counter->items(), 'An isolated property is not inherited.');
            }, $parent);
        });
    }

    public function test_closures_and_references_to_the_original_object_point_to_the_copy(): void
    {
        $original = new Counter();
        $copy = CoroutineLocal::upgrade($original, ['items']);

        self::assertInstanceOf(CoroutineLocalObject::class, $copy);
        self::assertInstanceOf(Counter::class, $copy);
        self::assertSame($copy, $copy->self());

        Context::run(function () use ($copy): void {
            $copy->push('scoped');
            self::assertSame(['scoped'], $copy->items(), 'The bound closure reads the copy\'s scoped items.');
        });
    }

    public function test_a_generated_class_is_reused_and_an_object_is_not_upgraded_twice(): void
    {
        $first = CoroutineLocal::upgrade(new Counter(), ['items']);
        $second = CoroutineLocal::upgrade(new Counter(), ['items']);

        self::assertSame($first::class, $second::class);
        self::assertSame($first, CoroutineLocal::upgrade($first, ['items']));
    }

    public function test_properties_a_class_does_not_have_are_left_out_and_typed_public_ones_work(): void
    {
        $counter = CoroutineLocal::upgrade(new Counter(), ['sum', 'missing']);

        Context::run(function () use ($counter): void {
            $counter->sum += 5;
            self::assertSame(5, $counter->sum);
        });

        self::assertSame(0, $counter->sum);
    }

    public function test_a_final_class_is_refused(): void
    {
        $this->expectException(LogicException::class);

        CoroutineLocal::upgrade(new Scope(), ['attributes']);
    }
}
