<?php

declare(strict_types=1);

namespace Nitromethane\State;

use Nitromethane\Coroutine\Context;
use Nitromethane\Coroutine\Scope;

/**
 * Makes some of an object's properties coroutine-local: every request reads and writes its own copy, filled from the
 * value the property had outside any request - the base.
 *
 * The properties are unset on the object, so that PHP hands every access - a read, a write, a write into the array a
 * property holds, passing it by reference, isset(), unset() - to the magic methods below, which find the current
 * scope's slot. A lazy-loading proxy works the same way. Property hooks would be faster, but on a property inherited
 * from a backed one PHP refuses a reference-returning get hook beside a set hook, and Laravel's code both assigns and
 * modifies the arrays in place.
 *
 * Two kinds of property:
 *
 *  - inheriting (the default): a scope starts from its parent scope's value, or the base. The container's instances,
 *    the router's current route, the translator's locale: a coroutine a request starts sees the request's.
 *  - isolated: every scope starts from the object's sealed state (nitroInitialize()), never from another scope's
 *    value. A connection's PDO, its transaction level, a Redis client: two coroutines can never share them. An
 *    object in the sealed state is cloned for each scope.
 *
 * The class using this trait lists the properties and calls nitroDetach() before anything writes to them. Names it
 * does not list go to the parent's magic methods, if it has any - the container's $app->service, for one.
 */
trait CoroutineLocalState
{
    /**
     * Values of the coroutine-local properties outside any scope.
     *
     * @var array<string, mixed>
     */
    private array $nitroBase = [];

    /**
     * The isolated properties, and the value each scope starts them from once the object is sealed.
     *
     * @var array<string, mixed>
     */
    private array $nitroIsolated = [];

    private bool $nitroSealed = false;

    /**
     * Moves the properties' values into the base and unsets them.
     *
     * @param list<string> $properties
     * @param list<string> $isolated
     */
    final protected function nitroDetach(array $properties, array $isolated = []): void
    {
        foreach ($properties as $property) {
            if (array_key_exists($property, $this->nitroBase)) {
                continue;
            }

            $this->nitroBase[$property] = $this->{$property} ?? null;
            unset($this->{$property});
        }

        foreach ($isolated as $property) {
            $this->nitroIsolated[$property] = null;
        }
    }

    /**
     * Takes the base values of the isolated properties as the state every scope starts from. Until then a scope
     * starts from whatever the base holds.
     */
    final public function nitroSeal(): void
    {
        foreach (array_keys($this->nitroIsolated) as $property) {
            $this->nitroIsolated[$property] = $this->nitroBase[$property];
        }

        $this->nitroSealed = true;
    }

    /**
     * @return array<string, mixed>
     */
    final public function nitroBaseState(): array
    {
        return $this->nitroBase;
    }

    final public function nitroIsCoroutineLocal(string $name): bool
    {
        return array_key_exists($name, $this->nitroBase);
    }

    /**
     * The value an isolated property starts from in a scope. A class overrides it for a property whose value has to
     * come from somewhere else - a pool.
     */
    protected function nitroInitialize(string $name, Scope $scope): mixed
    {
        return $this->nitroPristine($name);
    }

    /**
     * What an isolated property starts from in every scope: its sealed value, an object in it cloned.
     */
    final protected function nitroPristine(string $name): mixed
    {
        $value = $this->nitroSealed ? $this->nitroIsolated[$name] : $this->nitroBase[$name];

        return is_object($value) ? clone $value : $value;
    }

    public function &__get($name)
    {
        if (!array_key_exists($name, $this->nitroBase)) {
            if (method_exists(parent::class, '__get')) {
                $value = parent::__get($name);

                return $value;
            }

            trigger_error(sprintf('Undefined property: %s::$%s', static::class, $name), E_USER_WARNING);
            $value = null;

            return $value;
        }

        $scope = Context::current();
        if ($scope === null) {
            return $this->nitroBase[$name];
        }

        $id = spl_object_id($this);
        if (!isset($scope->state[$id]) || !array_key_exists($name, $scope->state[$id])) {
            $scope->state[$id][$name] = $this->nitroFill($name, $scope, $id);
        }

        return $scope->state[$id][$name];
    }

    public function __set($name, $value)
    {
        if (!array_key_exists($name, $this->nitroBase)) {
            if (method_exists(parent::class, '__set')) {
                parent::__set($name, $value);

                return;
            }

            $this->{$name} = $value;

            return;
        }

        $scope = Context::current();
        if ($scope === null) {
            $this->nitroBase[$name] = $value;

            return;
        }

        $scope->state[spl_object_id($this)][$name] = $value;
    }

    public function __isset($name)
    {
        if (!array_key_exists($name, $this->nitroBase)) {
            return method_exists(parent::class, '__isset') && parent::__isset($name);
        }

        return $this->__get($name) !== null;
    }

    public function __unset($name)
    {
        if (!array_key_exists($name, $this->nitroBase)) {
            if (method_exists(parent::class, '__unset')) {
                parent::__unset($name);
            }

            return;
        }

        $this->__set($name, null);
    }

    private function nitroFill(string $name, Scope $scope, int $id): mixed
    {
        if (array_key_exists($name, $this->nitroIsolated)) {
            return $this->nitroInitialize($name, $scope);
        }

        for ($parent = $scope->parent; $parent !== null; $parent = $parent->parent) {
            if (isset($parent->state[$id]) && array_key_exists($name, $parent->state[$id])) {
                return $parent->state[$id][$name];
            }
        }

        return $this->nitroBase[$name];
    }
}
