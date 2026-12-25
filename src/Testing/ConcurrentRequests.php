<?php

declare(strict_types=1);

namespace Nitromethane\Testing;

use Closure;
use Illuminate\Http\Request;
use Nitromethane\Coroutine\Context;
use Nitromethane\Coroutine\Engine;
use Nitromethane\HttpClient\KeptConnections;
use Nitromethane\Server\Lifecycle;
use Nitromethane\Server\Worker;
use Swoole\Coroutine;
use Swoole\Runtime;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Runs requests through a booted application concurrently, in one process, the way a server's worker would: each in
 * a coroutine and a scope of its own, all of them at once.
 *
 *     $responses = ConcurrentRequests::boot(base_path())->run([
 *         Request::create('/me', server: ['HTTP_X_USER' => '1']),
 *         Request::create('/me', server: ['HTTP_X_USER' => '2']),
 *     ]);
 *
 * What one request reads must not be what another one wrote. Make requests wait (on a query, an HTTP call,
 * Co::sleep()) between writing and reading, so that the others run in between.
 */
final class ConcurrentRequests
{
    public function __construct(public readonly Worker $worker) {}

    /**
     * @param array<string, mixed> $config config/nitro.php's values, the application's when empty
     */
    public static function boot(string $basePath, array $config = []): self
    {
        return new self(Worker::boot($basePath, $config));
    }

    /**
     * @param array<array-key, Request|string> $requests a Request, or a URI to GET
     * @return array<array-key, Response> under the requests' keys
     */
    public function run(array $requests): array
    {
        return self::concurrently(array_map(
            fn(Request|string $request): Closure => function () use ($request): Response {
                $request = is_string($request) ? Request::create($request) : $request;

                return Lifecycle::run(
                    Lifecycle::KIND_REQUEST,
                    $request->getMethod() . ' ' . $request->getRequestUri(),
                    function () use ($request): Response {
                        $response = $this->worker->handle($request);
                        $this->worker->terminate($request, $response);

                        return $response;
                    },
                );
            },
            $requests,
        ));
    }

    /**
     * Runs the callbacks concurrently, each in a coroutine and a scope of its own, with blocking functions yielding.
     *
     * @template T
     * @param array<array-key, Closure(): T> $callbacks
     * @return array<array-key, T>
     */
    public static function concurrently(array $callbacks): array
    {
        $engine = Engine::require();
        $results = [];
        $failures = [];

        Runtime::enableCoroutine($engine->allHooks());

        try {
            $engine->run(static function () use ($callbacks, &$results, &$failures): void {
                $channel = new Coroutine\Channel(max(1, count($callbacks)));

                foreach ($callbacks as $key => $callback) {
                    Coroutine::create(static function () use ($key, $callback, $channel, &$results, &$failures): void {
                        try {
                            $results[$key] = Context::run(static fn() => $callback());
                        } catch (Throwable $exception) {
                            $failures[$key] = $exception;
                        } finally {
                            $channel->push(true);
                        }
                    });
                }

                for ($i = count($callbacks); $i > 0; $i--) {
                    $channel->pop();
                }

                // they belong to this event loop
                KeptConnections::close();
            });
        } finally {
            Runtime::enableCoroutine(0);
        }

        if ($failures !== []) {
            throw reset($failures);
        }

        $ordered = [];
        foreach (array_keys($callbacks) as $key) {
            $ordered[$key] = $results[$key];
        }

        return $ordered;
    }
}
