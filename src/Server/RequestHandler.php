<?php

declare(strict_types=1);

namespace Nitromethane\Server;

use Nitromethane\Coroutine\Context;
use Nitromethane\Http\AccessLog;
use Nitromethane\Http\RequestFactory;
use Nitromethane\Http\ResponseEmitter;
use Nitromethane\Http\StaticFiles;
use Swoole\Coroutine\Channel;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Throwable;

/**
 * What the server's worker does with each request: a static file, or a scope of the request's own in which it goes
 * through the application's kernel, is answered, and the kernel terminates.
 *
 * A worker serves at most $maxConcurrent requests at once; a request beyond that waits for one of them to finish.
 * That keeps a worker's memory and its connection pools bounded under a burst.
 */
final class RequestHandler
{
    private ?Channel $slots = null;

    public function __construct(
        private readonly Worker $worker,
        private readonly RequestFactory $requests = new RequestFactory(),
        private readonly ResponseEmitter $responses = new ResponseEmitter(),
        private readonly ?StaticFiles $staticFiles = null,
        private readonly ?AccessLog $accessLog = null,
        private readonly int $maxConcurrent = 0,
    ) {}

    public function handle(SwooleRequest $swooleRequest, SwooleResponse $swooleResponse): void
    {
        $started = hrtime(true);

        if ($this->staticFiles?->serve($swooleRequest, $swooleResponse) === true) {
            $this->accessLog?->write($swooleRequest, 200, -1, $started);

            return;
        }

        $slots = $this->slots();
        $slots?->push(true);
        $status = 500;
        $length = 0;

        try {
            Context::run(fn() => Lifecycle::run(
                Lifecycle::KIND_REQUEST,
                self::nameOf($swooleRequest),
                function () use ($swooleRequest, $swooleResponse, &$status, &$length): void {
                    $request = $this->requests->make($swooleRequest);
                    $response = $this->worker->handle($request);
                    $status = $response->getStatusCode();
                    $length = strlen((string) ($response->getContent() ?: ''));

                    $this->responses->emit($response, $swooleResponse, $request->isMethod('HEAD'));
                    $this->worker->terminate($request, $response);
                },
            ));
        } catch (Throwable $exception) {
            $this->worker->report($exception);
            if ($swooleResponse->isWritable()) {
                $swooleResponse->status(500);
                $swooleResponse->end('Internal Server Error');
            }
        } finally {
            $slots?->pop();
            $this->accessLog?->write($swooleRequest, $status, $length, $started);
        }
    }

    /**
     * What the request asked for, until the router says what it is.
     */
    private static function nameOf(SwooleRequest $request): string
    {
        return strtoupper((string) ($request->server['request_method'] ?? 'GET')) . ' '
            . ($request->server['request_uri'] ?? '/');
    }

    private function slots(): ?Channel
    {
        if ($this->maxConcurrent <= 0 || Context::coroutineId() <= 0) {
            return null;
        }

        return $this->slots ??= new Channel($this->maxConcurrent);
    }
}
