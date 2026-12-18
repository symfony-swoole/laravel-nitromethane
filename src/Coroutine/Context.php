<?php

declare(strict_types=1);

namespace Nitromethane\Coroutine;

use Closure;
use Swoole\Coroutine;

/**
 * Which scope the running code belongs to.
 *
 * A request's coroutine enters a scope and is found by its coroutine id. A coroutine started inside it (by
 * Co::concurrent(), Co::go() or a plain go() of the application's own) finds the scope by walking up its parents, and
 * remembers it in its own coroutine context. Code outside any scope - booting the worker, a timer, a test without
 * coroutines - gets null and works on the base values.
 *
 * Without OpenSwoole or Swoole at all (artisan, PHP-FPM, a PHPUnit run) there are no coroutines, and a scope entered
 * with run() is the one current scope of the process.
 */
final class Context
{
    private const string KEY = 'nitromethane.scope';

    /**
     * Scopes of the coroutines that entered one, by coroutine id. Kept apart from the coroutine context, which costs
     * a call and an ArrayObject lookup on every access of a coroutine-local property.
     *
     * @var array<int, Scope>
     */
    private static array $byCoroutine = [];

    /**
     * The scope of code that runs outside coroutines.
     */
    private static ?Scope $main = null;

    private static ?bool $coroutines = null;

    public static function current(): ?Scope
    {
        $cid = self::coroutineId();

        if ($cid < 0) {
            return self::$main;
        }

        return self::$byCoroutine[$cid] ?? self::lookup($cid);
    }

    /**
     * Opens a scope for the running coroutine (or for the process, outside coroutines). With a parent it is that
     * parent's child: a coroutine started by a request.
     */
    public static function enter(?Scope $parent = null, string $kind = 'request'): Scope
    {
        $scope = new Scope($parent, $kind);
        $cid = self::coroutineId();

        if ($cid < 0) {
            self::$main = $scope;
        } else {
            self::$byCoroutine[$cid] = $scope;
        }

        return $scope;
    }

    /**
     * Closes the scope and forgets it. The scope that was current outside coroutines before it was entered is the
     * current one again.
     */
    public static function leave(Scope $scope, ?Scope $previous = null): void
    {
        $cid = self::coroutineId();

        try {
            $scope->close();
        } finally {
            if ($cid < 0) {
                self::$main = $previous;
            } elseif ((self::$byCoroutine[$cid] ?? null) === $scope) {
                unset(self::$byCoroutine[$cid]);
            }
        }
    }

    /**
     * Runs the callback in a scope of its own, closed when it returns.
     *
     * @template T
     * @param Closure(Scope): T $callback
     * @return T
     */
    public static function run(Closure $callback, ?Scope $parent = null, string $kind = 'request'): mixed
    {
        $previous = self::coroutineId() < 0 ? self::$main : null;
        $scope = self::enter($parent, $kind);

        try {
            return $callback($scope);
        } finally {
            self::leave($scope, $previous);
        }
    }

    /**
     * Runs the callback on the base values: what a service constructed during a request writes in its constructor
     * belongs to every request, not to the one that happened to construct it first.
     *
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    public static function withoutScope(Closure $callback): mixed
    {
        $cid = self::coroutineId();

        if ($cid < 0) {
            $previous = self::$main;
            self::$main = null;

            try {
                return $callback();
            } finally {
                self::$main = $previous;
            }
        }

        $previous = self::$byCoroutine[$cid] ?? null;
        $context = Coroutine::getContext();
        $remembered = $context !== null && isset($context[self::KEY]) ? $context[self::KEY] : null;
        unset(self::$byCoroutine[$cid]);
        if ($context !== null) {
            $context[self::KEY] = false;
        }

        try {
            return $callback();
        } finally {
            if ($previous !== null) {
                self::$byCoroutine[$cid] = $previous;
            }
            if ($context !== null) {
                if ($remembered === null) {
                    unset($context[self::KEY]);
                } else {
                    $context[self::KEY] = $remembered;
                }
            }
        }
    }

    public static function coroutineId(): int
    {
        if (self::$coroutines ??= class_exists(Coroutine::class, false) || extension_loaded('swoole')
            || extension_loaded('openswoole')) {
            return Coroutine::getCid();
        }

        return -1;
    }

    /**
     * How many coroutines hold a scope of their own right now - the requests a worker is serving.
     */
    public static function open(): int
    {
        return count(self::$byCoroutine) + (self::$main !== null ? 1 : 0);
    }

    /**
     * Forgets every scope without closing it: for a test that tears its application down.
     */
    public static function reset(): void
    {
        self::$byCoroutine = [];
        self::$main = null;
    }

    private static function lookup(int $cid): ?Scope
    {
        $context = Coroutine::getContext();
        if ($context === null) {
            return null;
        }

        if (isset($context[self::KEY])) {
            return $context[self::KEY] ?: null;
        }

        $scope = null;
        $parent = Coroutine::getPcid($cid);
        while (is_int($parent) && $parent > 0) {
            if (isset(self::$byCoroutine[$parent])) {
                $scope = self::$byCoroutine[$parent];
                break;
            }

            $parentContext = Coroutine::getContext($parent);
            if ($parentContext !== null && isset($parentContext[self::KEY])) {
                $scope = $parentContext[self::KEY] ?: null;
                break;
            }

            $parent = Coroutine::getPcid($parent);
        }

        if ($scope === null || $scope->isClosed()) {
            $context[self::KEY] = false;

            return null;
        }

        // A coroutine the application started with go() inside a request: it sees the request's state, but keeps
        // its own connections, and gives them back when it ends.
        $child = new Scope($scope, 'coroutine');
        self::$byCoroutine[$cid] = $child;
        $context[self::KEY] = $child;
        Coroutine::defer(static fn() => self::leave($child));

        return $child;
    }
}
