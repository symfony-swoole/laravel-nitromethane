<?php

declare(strict_types=1);

namespace Nitromethane\Server;

use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Nitromethane\Events\RequestHandled;
use Nitromethane\Events\RequestReceived;
use Nitromethane\Events\RequestTerminated;
use Nitromethane\Foundation\Application;
use Nitromethane\LeakDetection\LeakDetector;
use Nitromethane\Runtime\CoroutineRuntime;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * One booted application, serving request after request - many at once with coroutines.
 *
 * The server makes one per worker process as the worker starts; a test makes one to run requests concurrently in its
 * own process (Testing\ConcurrentRequests). Requests must be handled inside a scope (Coroutine\Context): the server's
 * request handler opens one per request.
 */
final class Worker
{
    private readonly HttpKernel $kernel;

    private ?LeakDetector $leakDetector = null;

    /**
     * @param list<string> $warnings what the runtime could not make coroutine-safe
     */
    private function __construct(
        public readonly Application $app,
        public readonly array $warnings,
    ) {
        $this->kernel = $app->make(HttpKernel::class);
    }

    /**
     * Boots the application of bootstrap/app.php under the base path.
     *
     * @param array<string, mixed> $config config/nitro.php's values, taken from the application when empty
     * @param (Closure(Application): void)|null $booted runs once the application is booted, before it is sealed
     */
    public static function boot(string $basePath, array $config = [], ?Closure $booted = null): self
    {
        // the worker serves HTTP: packages that check runningInConsole() - to register routes, to record - must see a
        // web request, as under PHP-FPM, although PHP itself runs from the command line
        $_ENV['APP_RUNNING_IN_CONSOLE'] = $_SERVER['APP_RUNNING_IN_CONSOLE'] = 'false';
        putenv('APP_RUNNING_IN_CONSOLE=false');

        $app = require rtrim($basePath, '/') . '/bootstrap/app.php';
        $app = CoroutineRuntime::ensureCoroutineApplication($app);

        return self::bootApplication($app, $config, $booted);
    }

    /**
     * Boots an application made elsewhere - by a test - that the kernel has not bootstrapped yet.
     *
     * @param array<string, mixed> $config
     * @param (Closure(Application): void)|null $booted
     */
    public static function bootApplication(Application $app, array $config = [], ?Closure $booted = null): self
    {
        $runtime = new CoroutineRuntime($config);
        $runtime->install($app);

        Request::enableHttpMethodParameterOverride();
        $app->make(HttpKernel::class)->bootstrap();

        if (array_key_exists('coroutines', $config)) {
            $app['config']->set('nitro.coroutines', (bool) $config['coroutines']);
        }

        if ($booted !== null) {
            $booted($app);
        }

        $runtime->seal($app);

        $worker = new self($app, $runtime->warnings());
        $app->instance(self::class, $worker);

        $leakDetection = (array) ($config['leak_detection'] ?? $app['config']->get('nitro.leak_detection', []));
        if (($leakDetection['enabled'] ?? false) === true) {
            $leakDetection['ignore'] = [...(array) ($leakDetection['ignore'] ?? []), ...$runtime->sharedByDesign()];
            $worker->leakDetector = LeakDetector::fromConfig($app, $leakDetection);
        }

        return $worker;
    }

    /**
     * Runs the request through the kernel. Call it inside the request's scope.
     */
    public function handle(Request $request): Response
    {
        $this->leakDetector?->requestStarted();
        $this->app['events']->dispatch(new RequestReceived($this->app, $request));

        try {
            $response = $this->kernel->handle($request);
        } catch (Throwable $exception) {
            $response = $this->render($request, $exception);
        }

        $this->app['events']->dispatch(new RequestHandled($this->app, $request, $response));

        return $response;
    }

    /**
     * Terminates the kernel for the request, once its response is sent: terminable middleware, terminating
     * callbacks, deferred work. Call it inside the request's scope.
     */
    public function terminate(Request $request, Response $response): void
    {
        try {
            $this->kernel->terminate($request, $response);
            $this->app['events']->dispatch(new RequestTerminated($this->app, $request, $response));
        } catch (Throwable $exception) {
            $this->report($exception);
        } finally {
            $this->leakDetector?->requestFinished($request);
        }
    }

    public function report(Throwable $exception): void
    {
        try {
            $this->app->make(ExceptionHandler::class)->report($exception);
        } catch (Throwable) {
            error_log((string) $exception);
        }
    }

    private function render(Request $request, Throwable $exception): Response
    {
        $this->report($exception);

        try {
            return $this->app->make(ExceptionHandler::class)->render($request, $exception);
        } catch (Throwable) {
            return new Response('Internal Server Error', 500);
        }
    }
}
