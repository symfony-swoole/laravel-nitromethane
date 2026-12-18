<?php

declare(strict_types=1);

namespace Nitromethane\Coroutine;

use Throwable;

/**
 * The state one request (or task, or message) keeps apart from every other one running in the same worker.
 *
 * Shared services keep the values they had when the worker booted - their base. The properties listed as
 * coroutine-local (CoroutineLocalState) are read and written here instead: the first access in a scope copies the
 * base value in, and every write after that stays here. PHP copies arrays on write, so a scope that only reads holds
 * nothing but a reference to the base.
 *
 * A child scope (a coroutine started inside a request, by Co::concurrent() or go()) reads its parent's values for the
 * properties that inherit - the request, the signed-in user, everything resolved so far - and the base for the
 * isolated ones, such as a database connection's PDO, which two coroutines can never share.
 *
 * Callbacks deferred to the scope run when it closes, last in first out: that is where pooled connections go back.
 */
final class Scope
{
    private static int $sequence = 0;

    public readonly int $id;

    /**
     * Values of coroutine-local properties, by object id and property name.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $state = [];

    /**
     * Whatever the application or an integration wants to keep for the length of this scope.
     *
     * @var array<string, mixed>
     */
    public array $attributes = [];

    /**
     * @var list<callable(Scope): void>
     */
    private array $deferred = [];

    private bool $closed = false;

    public function __construct(
        public readonly ?Scope $parent = null,
        public readonly string $kind = 'request',
    ) {
        $this->id = ++self::$sequence;
    }

    /**
     * Runs the callback when the scope closes, after everything registered later.
     *
     * @param callable(Scope): void $callback
     */
    public function defer(callable $callback): void
    {
        if ($this->closed) {
            $callback($this);

            return;
        }

        $this->deferred[] = $callback;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * The root scope this one was started from: the request itself, for a coroutine the request started.
     */
    public function root(): self
    {
        $scope = $this;
        while ($scope->parent !== null) {
            $scope = $scope->parent;
        }

        return $scope;
    }

    /**
     * Runs the deferred callbacks and lets go of the state. The first exception a callback throws is rethrown once
     * all of them ran, so one failing release does not keep the others from running.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $failure = null;

        while (($callback = array_pop($this->deferred)) !== null) {
            try {
                $callback($this);
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        $this->state = [];
        $this->attributes = [];

        if ($failure !== null) {
            throw $failure;
        }
    }
}
