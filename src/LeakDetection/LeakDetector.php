<?php

declare(strict_types=1);

namespace Nitromethane\LeakDetection;

use Closure;
use Illuminate\Http\Request;
use Nitromethane\Coroutine\Context;
use Nitromethane\Foundation\Application;
use Nitromethane\State\CoroutineLocalObject;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Throwable;
use UnitEnum;
use WeakMap;

/**
 * Finds state that requests share and change: the leaks that let one request see another's data.
 *
 * Whenever no request is running in the worker, it takes a fingerprint of the shared services - the instances the
 * container holds outside any request, and the objects they hold, a few levels deep - and of the static properties of
 * the watched classes. When the worker is idle again, it compares: a property whose value changed was written by one
 * of the requests that ran in between, in state every request shares. Each such property is logged once per worker,
 * with the requests that ran.
 *
 * Lazily filled caches change too, once (a translation group loaded, a view path found); list the ones that are fine
 * to share in config/nitro.php (leak_detection.ignore). Coroutine-local properties are not shared, and not checked.
 *
 * It costs a walk over the shared objects around every idle period: for development, staging and tests.
 */
final class LeakDetector
{
    /**
     * Caches Laravel fills as requests come, shared by design.
     */
    private const array IGNORED = [
        'Illuminate\Translation\Translator::loaded',
        'Illuminate\Translation\Translator::parsed',
        'Illuminate\Events\Dispatcher::wildcardsCache',
        'Illuminate\View\Factory::pathEngineCache',
        'Illuminate\View\Factory::normalizedNameCache',
        'Illuminate\View\FileViewFinder::views',
        'Illuminate\View\Engines\CompilerEngine::compiledOrNotExpired',
        'Illuminate\View\Engines\CompilerEngine::lastCompiled',
        'Illuminate\View\Engines\EngineResolver::resolved',
        'Illuminate\Cache\ArrayStore::storage',
        'Illuminate\Database\DatabaseManager::connections',
        'Illuminate\Redis\RedisManager::connections',
        'Illuminate\Cache\CacheManager::stores',
        'Illuminate\Queue\QueueManager::connections',
        'Illuminate\Log\LogManager::channels',
        'Illuminate\Support\Manager::drivers',
        'Illuminate\Support\MultipleInstanceManager::instances',
        'Illuminate\Routing\Route::parameters',
        'Illuminate\Routing\Route::originalParameters',
        'Illuminate\Routing\Route::compiled',
        'Illuminate\Routing\Route::parameterNames',
        'Illuminate\Routing\Route::computedMiddleware',
        'Illuminate\Routing\RouteCollection::allRoutes',
        'Illuminate\Routing\CompiledRouteCollection::nameCache',
        'Illuminate\Routing\ControllerDispatcher::container',
        'Illuminate\Foundation\Http\Kernel::requestLifecycleDurationHandlers',
        'Illuminate\Database\Connection::latestPdoTypeRetrieved',
        'Illuminate\Database\Connection::reconnecting',
        'Illuminate\Validation\Factory::verifier',
        'Illuminate\Encryption\Encrypter::previousKeys',
        'Illuminate\Container\Container::checkedForAttributeBindings',
        'Illuminate\Container\Container::checkedForSingletonOrScopedAttributes',
        'Illuminate\Foundation\Exceptions\Handler::reportedExceptionMap',
        'Illuminate\Log\Logger::logger',
        'Monolog\Logger::microsecondTimestamps',
        'Monolog\Handler\StreamHandler::stream',
        'Monolog\Handler\StreamHandler::dirCreated',
        'Monolog\Handler\StreamHandler::errorMessage',
        'Monolog\Handler\StreamHandler::retrying',
        'Monolog\Handler\StreamHandler::inodeUrl',
        'Monolog\Handler\StreamHandler::streamWriteErrors',
        'Illuminate\Session\Store::started',
        // compiling a view is serialized per worker (CompilesOneViewAtATime): its state is the compiler's own
        'Illuminate\View\Compilers\BladeCompiler::*',
        'Illuminate\Testing\LoggedExceptionCollection::*',
        'Symfony\Component\HttpFoundation\Request::trustedProxies',
    ];

    /**
     * Static properties outside the application's own namespaces that requests change at their peril.
     */
    private const array WATCHED_STATICS = [
        'Illuminate\Database\Eloquent\Model' => ['unguarded', 'dispatcher', 'ignoreOnTouch', 'isBroadcasting'],
        'Illuminate\Support\Carbon' => ['testNow'],
        'Carbon\Carbon' => ['testNow', 'locale'],
        'Illuminate\Support\Str' => ['uuidFactory', 'ulidFactory', 'randomStringFactory'],
        'Illuminate\Pagination\AbstractPaginator' => ['currentPathResolver', 'currentPageResolver', 'queryStringResolver'],
        'Illuminate\Http\Resources\Json\JsonResource' => ['wrap'],
    ];

    private int $running = 0;

    /**
     * @var list<string>
     */
    private array $requests = [];

    /**
     * @var array<string, string>|null
     */
    private ?array $snapshot = null;

    /**
     * @var array<string, true>
     */
    private array $reported = [];

    /**
     * @var list<array{property: string, requests: list<string>}>
     */
    private array $leaks = [];

    /**
     * @var array<string, true>
     */
    private readonly array $ignored;

    /**
     * @param list<string> $namespaces whose classes' static properties are watched
     * @param list<string> $ignore "Class::property" changes that are fine
     * @param (Closure(string, list<string>): void)|null $report called for each leak found
     */
    public function __construct(
        private readonly Application $app,
        private readonly array $namespaces = ['App\\'],
        array $ignore = [],
        private readonly int $depth = 3,
        private readonly ?Closure $report = null,
    ) {
        $this->ignored = array_fill_keys([...self::IGNORED, ...$ignore], true);
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromConfig(Application $app, array $config): self
    {
        return new self(
            $app,
            array_values((array) ($config['namespaces'] ?? ['App\\'])),
            array_values((array) ($config['ignore'] ?? [])),
            (int) ($config['depth'] ?? 3),
        );
    }

    public function requestStarted(): void
    {
        if ($this->running++ === 0) {
            $this->requests = [];
            $this->snapshot = Context::withoutScope($this->fingerprint(...));
        }
    }

    public function requestFinished(Request $request): void
    {
        $this->requests[] = $request->getMethod() . ' ' . $request->getRequestUri();

        if (--$this->running > 0 || $this->snapshot === null) {
            return;
        }

        $before = $this->snapshot;
        $after = Context::withoutScope($this->fingerprint(...));
        $this->snapshot = null;

        foreach ($before as $key => $value) {
            if (!array_key_exists($key, $after) || $after[$key] === $value || isset($this->reported[$key])) {
                continue;
            }

            $this->reported[$key] = true;
            $this->leaks[] = ['property' => $key, 'requests' => $this->requests];
            $this->reportLeak($key, $this->requests);
        }
    }

    /**
     * Every leak found so far.
     *
     * @return list<array{property: string, requests: list<string>}>
     */
    public function leaks(): array
    {
        return $this->leaks;
    }

    /**
     * @param list<string> $requests
     */
    private function reportLeak(string $property, array $requests): void
    {
        if ($this->report !== null) {
            ($this->report)($property, $requests);

            return;
        }

        try {
            $this->app->make(LoggerInterface::class)->warning(sprintf(
                '[nitromethane] Shared state changed by a request: %s, while serving %s. Make it coroutine-local '
                . '(config/nitro.php, state.services) or ignore it (leak_detection.ignore) if it is shared by design.',
                $property,
                implode(', ', array_slice(array_unique($requests), 0, 5)),
            ));
        } catch (Throwable) {
            error_log(sprintf('[nitromethane] Shared state changed by a request: %s', $property));
        }
    }

    /**
     * @return array<string, string> fingerprints by "path::property"
     */
    private function fingerprint(): array
    {
        $fingerprints = [];
        /** @var WeakMap<object, true> $seen */
        $seen = new WeakMap();
        // the container's own state is coroutine-local; what it holds is walked from its instances below
        $seen[$this->app] = true;

        foreach ($this->app->nitroBaseState()['instances'] ?? [] as $abstract => $instance) {
            if (is_object($instance) && $instance !== $this->app && !$instance instanceof \Nitromethane\Server\Worker) {
                $this->walk($instance, (string) $abstract, $this->depth, $fingerprints, $seen);
            }
        }

        // the container's shared bindings, aliases and callbacks: written while booting, never by a request
        foreach ($this->app->nitroSharedState() as $property => $value) {
            $fingerprints['app::' . $property] = $this->value($value);
        }

        foreach ($this->watchedStatics() as $class => $properties) {
            $reflection = new ReflectionClass($class);
            foreach ($properties as $property) {
                if (!$reflection->hasProperty($property)) {
                    continue;
                }

                $static = $reflection->getProperty($property);
                if (!$static->isStatic() || $this->isIgnored($class, $property)) {
                    continue;
                }

                $fingerprints[$class . '::$' . $property] = $this->value(
                    $static->isInitialized() ? $static->getValue() : null,
                );
            }
        }

        return $fingerprints;
    }

    /**
     * @param array<string, string> $fingerprints
     * @param WeakMap<object, true> $seen
     */
    private function walk(object $object, string $path, int $depth, array &$fingerprints, WeakMap $seen): void
    {
        if (isset($seen[$object]) || $object instanceof \Closure || $object instanceof UnitEnum) {
            return;
        }

        $seen[$object] = true;

        foreach ((array) $object as $mangled => $value) {
            $name = self::propertyName((string) $mangled);
            if ($object instanceof CoroutineLocalObject && str_starts_with($name, 'nitro')) {
                continue;
            }

            if ($this->isIgnoredOn($object, $name)) {
                continue;
            }

            $fingerprints[$path . '::' . $name] = $this->value($value);

            if ($depth <= 1) {
                continue;
            }

            if (is_object($value)) {
                $this->walk($value, $path . '->' . $name, $depth - 1, $fingerprints, $seen);
            } elseif (is_array($value) && count($value) <= 64) {
                foreach ($value as $key => $item) {
                    if (is_object($item)) {
                        $this->walk($item, sprintf('%s->%s[%s]', $path, $name, $key), $depth - 1, $fingerprints, $seen);
                    }
                }
            }
        }
    }

    private function value(mixed $value, int $depth = 2): string
    {
        return match (true) {
            is_object($value) => $value::class . '#' . spl_object_id($value),
            is_array($value) => $depth > 0
                ? 'array(' . count($value) . ')' . md5(implode('|', array_map(
                    fn($key, $item): string => $key . '=' . $this->value($item, $depth - 1),
                    array_keys($value),
                    $value,
                )))
                : 'array(' . count($value) . ')',
            is_resource($value) => 'resource#' . (int) $value,
            default => var_export($value, true),
        };
    }

    private function isIgnoredOn(object $object, string $property): bool
    {
        for ($class = $object::class; $class !== false; $class = get_parent_class($class)) {
            if ($this->isIgnored($class, $property)) {
                return true;
            }
        }

        foreach (class_implements($object) as $interface) {
            if ($this->isIgnored($interface, $property)) {
                return true;
            }
        }

        return false;
    }

    private function isIgnored(string $class, string $property): bool
    {
        return isset($this->ignored[$class . '::' . $property]) || isset($this->ignored[$class . '::*']);
    }

    /**
     * @return array<class-string, list<string>>
     */
    private function watchedStatics(): array
    {
        $watched = [];
        foreach (self::WATCHED_STATICS as $class => $properties) {
            if (class_exists($class, false)) {
                $watched[$class] = $properties;
            }
        }

        foreach (get_declared_classes() as $class) {
            foreach ($this->namespaces as $namespace) {
                if (!str_starts_with($class, $namespace)) {
                    continue;
                }

                $reflection = new ReflectionClass($class);
                if ($reflection->isInternal() || $reflection->isAnonymous()) {
                    continue;
                }

                foreach ($reflection->getProperties() as $property) {
                    if ($property->isStatic() && $property->getDeclaringClass()->getName() === $class) {
                        $watched[$class][] = $property->getName();
                    }
                }
            }
        }

        return $watched;
    }

    private static function propertyName(string $mangled): string
    {
        $position = strrpos($mangled, "\0");

        return $position === false ? $mangled : substr($mangled, $position + 1);
    }
}
