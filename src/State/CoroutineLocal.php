<?php

declare(strict_types=1);

namespace Nitromethane\State;

use Closure;
use LogicException;
use Nitromethane\Coroutine\Context;
use ReflectionClass;
use ReflectionFunction;
use ReflectionProperty;

/**
 * Turns a shared service into one whose listed properties are coroutine-local, without the application changing a
 * line: a subclass is generated that uses CoroutineLocalState, and the service is copied into an instance of it.
 *
 * For a service the container has not built yet, register the upgrade with the container's extend(): it is applied as
 * the service is built, before anything else holds it. Closures the service bound to itself in its constructor - the
 * auth manager's user resolver, for one - are bound to the copy.
 */
final class CoroutineLocal
{
    /**
     * @var array<string, class-string>
     */
    private static array $generated = [];

    /**
     * Every object with coroutine-local state made so far, to seal them once the worker has booted.
     *
     * @var \WeakMap<CoroutineLocalObject, true>|null
     */
    private static ?\WeakMap $objects = null;

    /**
     * Remembers an object to seal with the others once the worker has booted.
     */
    public static function track(CoroutineLocalObject $object): void
    {
        self::$objects ??= new \WeakMap();
        self::$objects[$object] = true;
    }

    /**
     * The coroutine-local properties of every class made so far, and of the application: under each generated class,
     * and under each class that declares one of them. For tools that watch writes to shared objects - an access to a
     * coroutine-local property reads or writes the current request's copy, never the shared object.
     *
     * @return array<class-string, list<string>>
     */
    public static function properties(): array
    {
        $properties = [
            \Nitromethane\Foundation\Application::class => \Nitromethane\Foundation\Application::COROUTINE_LOCAL_PROPERTIES,
        ];
        foreach (self::$generated as $class) {
            $properties[$class] = $class::NITRO_PROPERTIES;
        }

        foreach ($properties as $class => $names) {
            foreach ($names as $name) {
                if (!property_exists($class, $name)) {
                    continue;
                }

                $declaring = (new ReflectionProperty($class, $name))->getDeclaringClass()->getName();
                if ($declaring !== $class) {
                    $properties[$declaring][] = $name;
                }
            }
        }

        return array_map(static fn(array $names): array => array_values(array_unique($names)), $properties);
    }

    /**
     * Seals every object made so far: from here on a scope starts their isolated properties from what they hold now.
     */
    public static function sealAll(): void
    {
        foreach (self::$objects ?? [] as $object => $_) {
            $object->nitroSeal();
        }
    }

    /**
     * The generated subclass of $class with the given coroutine-local properties.
     *
     * @param class-string $class
     * @param list<string> $properties
     * @param list<string> $isolated
     * @param list<trait-string> $traits methods the subclass overrides, such as the router's, which hands each request
     *                                   a route of its own
     * @return class-string
     */
    public static function classFor(string $class, array $properties, array $isolated = [], array $traits = []): string
    {
        $properties = self::existingProperties($class, $properties);
        $isolated = array_values(array_intersect($isolated, $properties));
        sort($properties);
        sort($isolated);
        $key = $class . '|' . implode(',', $properties) . '|' . implode(',', $isolated) . '|' . implode(',', $traits);

        if (isset(self::$generated[$key])) {
            return self::$generated[$key];
        }

        $reflection = new ReflectionClass($class);
        if ($reflection->isFinal()) {
            throw new LogicException(sprintf('%s is final: its state cannot be made coroutine-local.', $class));
        }

        if (in_array(CoroutineLocalState::class, self::traitsOf($reflection), true)) {
            throw new LogicException(sprintf('%s already keeps coroutine-local state.', $class));
        }

        $short = 'CoroutineLocal_' . str_replace('\\', '_', $class) . '_' . substr(md5($key), 0, 10);
        $generated = 'Nitromethane\\Generated\\' . $short;

        if (!class_exists($generated, false)) {
            eval(self::code($short, $reflection, $properties, $isolated, $traits));
        }

        /** @var class-string $generated */
        return self::$generated[$key] = $generated;
    }

    /**
     * A copy of the object, of the generated subclass, with the listed properties coroutine-local and their current
     * values as the base.
     *
     * @template T of object
     * @param T $object
     * @param list<string> $properties
     * @param list<string> $isolated
     * @param array<string, mixed> $reset base values to start from instead of the object's own
     * @param list<trait-string> $traits
     * @return T
     */
    public static function upgrade(
        object $object,
        array $properties,
        array $isolated = [],
        array $reset = [],
        array $traits = [],
    ): object {
        if ($object instanceof CoroutineLocalObject) {
            return $object;
        }

        $class = self::classFor($object::class, $properties, $isolated, $traits);
        /** @var T $copy */
        $copy = (new ReflectionClass($class))->newInstanceWithoutConstructor();

        for ($reflection = new ReflectionClass($object); $reflection !== false; $reflection = $reflection->getParentClass()) {
            foreach ($reflection->getProperties() as $property) {
                if ($property->isStatic() || $property->getDeclaringClass()->getName() !== $reflection->getName()
                    || !$property->isInitialized($object)) {
                    continue;
                }

                self::assign($copy, $property, self::rebound($property->getValue($object), $object, $copy));
            }
        }

        foreach (get_object_vars($object) as $name => $value) {
            if (!property_exists($copy, $name)) {
                $copy->{$name} = self::rebound($value, $object, $copy);
            }
        }

        foreach ($reset as $name => $value) {
            if (property_exists($copy, $name)) {
                Closure::bind(static function () use ($copy, $name, $value): void {
                    $copy->{$name} = $value;
                }, null, $copy::class)();
            }
        }

        Closure::bind(static function () use ($copy): void {
            $copy->nitroDetach($copy::NITRO_PROPERTIES, $copy::NITRO_ISOLATED);
        }, null, $copy::class)();
        self::track($copy);

        return $copy;
    }

    /**
     * @param class-string $class
     * @param list<string> $properties
     * @return list<string>
     */
    private static function existingProperties(string $class, array $properties): array
    {
        $existing = [];
        foreach (array_unique($properties) as $name) {
            if (!property_exists($class, $name)) {
                continue;
            }

            $property = new ReflectionProperty($class, $name);
            if ($property->isStatic() || $property->isPrivate() || $property->isReadOnly()
                || ($property->hasHooks())) {
                throw new LogicException(sprintf(
                    '%s::$%s is static, private, readonly or hooked: it cannot be made coroutine-local.',
                    $class,
                    $name,
                ));
            }

            $existing[] = $name;
        }

        return $existing;
    }

    /**
     * @param list<string> $properties
     * @param list<string> $isolated
     * @param list<trait-string> $traits
     */
    private static function code(
        string $short,
        ReflectionClass $parent,
        array $properties,
        array $isolated,
        array $traits,
    ): string {
        $constructor = '';
        $parentConstructor = $parent->getConstructor();
        if ($parentConstructor !== null && $parentConstructor->isPublic()) {
            $constructor = <<<'PHP'
                public function __construct(mixed ...$arguments)
                {
                    $this->nitroDetach(self::NITRO_PROPERTIES, self::NITRO_ISOLATED);
                    \Nitromethane\State\CoroutineLocal::track($this);
                    \Nitromethane\Coroutine\Context::withoutScope(fn() => parent::__construct(...$arguments));
                }
            PHP;
        }

        $uses = '    use \\' . CoroutineLocalState::class . ";\n";
        foreach ($traits as $trait) {
            $overrides = array_intersect(
                array_map(static fn($method) => $method->getName(), (new ReflectionClass($trait))->getMethods()),
                array_map(static fn($method) => $method->getName(), (new ReflectionClass(CoroutineLocalState::class))->getMethods()),
            );
            $uses .= "    use \\{$trait}" . ($overrides === [] ? ";\n" : " {\n" . implode('', array_map(
                static fn(string $method): string => "        \\{$trait}::{$method} insteadof \\" . CoroutineLocalState::class . ";\n",
                $overrides,
            )) . "    }\n");
        }

        return sprintf(
            "namespace Nitromethane\\Generated;\n\nclass %s extends \\%s implements \\%s\n{\n%s\n"
            . "    public const array NITRO_PROPERTIES = %s;\n    public const array NITRO_ISOLATED = %s;\n\n%s\n}\n",
            $short,
            $parent->getName(),
            CoroutineLocalObject::class,
            $uses,
            var_export($properties, true),
            var_export($isolated, true),
            $constructor,
        );
    }

    /**
     * @return list<string>
     */
    private static function traitsOf(ReflectionClass $class): array
    {
        $traits = [];
        for (; $class !== false; $class = $class->getParentClass()) {
            $traits = [...$traits, ...$class->getTraitNames()];
        }

        return $traits;
    }

    private static function assign(object $copy, ReflectionProperty $property, mixed $value): void
    {
        if ($property->isReadOnly() || $property->isPrivate()) {
            Closure::bind(static function () use ($copy, $property, $value): void {
                $copy->{$property->getName()} = $value;
            }, null, $property->getDeclaringClass()->getName())();

            return;
        }

        $property->setValue($copy, $value);
    }

    /**
     * The value with the original object replaced by the copy: a closure bound to it is bound to the copy, and the
     * object itself in an array (two levels deep) is the copy - the view factory shares itself with every view as
     * "__env", the shape of a manager's custom creators is an array of closures bound to it.
     */
    private static function rebound(mixed $value, object $original, object $copy, int $depth = 2): mixed
    {
        if ($value === $original) {
            return $copy;
        }

        if ($value instanceof Closure) {
            $function = new ReflectionFunction($value);
            if ($function->getClosureThis() === $original) {
                return Closure::bind($value, $copy, $function->getClosureScopeClass()?->getName() ?? $copy::class);
            }

            return $value;
        }

        if (is_array($value) && $depth > 0) {
            foreach ($value as $key => $item) {
                if ($item === $original || $item instanceof Closure || is_array($item)) {
                    $value[$key] = self::rebound($item, $original, $copy, $depth - 1);
                }
            }
        }

        return $value;
    }
}
