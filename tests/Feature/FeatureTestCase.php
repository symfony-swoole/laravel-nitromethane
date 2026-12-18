<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Feature;

use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Nitromethane\Coroutine\Context;
use Nitromethane\Coroutine\Engine;
use Nitromethane\Pool\Pools;
use Nitromethane\Testing\ConcurrentRequests;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Boots the fixture application as a server's worker does and runs requests through it concurrently, in process.
 */
abstract class FeatureTestCase extends TestCase
{
    protected const string APP = __DIR__ . '/../Fixtures/app';

    protected ConcurrentRequests $requests;

    /**
     * @param array<string, mixed> $config
     */
    protected function boot(array $config = []): ConcurrentRequests
    {
        if (Engine::detect() === null) {
            self::markTestSkipped('Neither OpenSwoole nor Swoole is loaded.');
        }

        return $this->requests = ConcurrentRequests::boot(self::APP, $config);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->boot();
    }

    protected function tearDown(): void
    {
        HandleExceptions::flushState($this);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Context::reset();
        Pools::reset();
        \Nitromethane\Server\Lifecycle::forget();
        parent::tearDown();
    }

    /**
     * @param array<array-key, Request|string> $requests
     * @return array<array-key, array<string, mixed>>
     */
    protected function json(array $requests): array
    {
        return array_map(
            static function (Response $response): array {
                self::assertSame(200, $response->getStatusCode(), self::errorOf((string) $response->getContent()));

                return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            },
            $this->requests->run($requests),
        );
    }

    /**
     * The exception message of Laravel's error page, rather than the whole page.
     */
    protected static function errorOf(string $content): string
    {
        return preg_match('/<title>(.*?)<\/title>/s', $content, $match) === 1
            ? html_entity_decode($match[1])
            : substr($content, 0, 2000);
    }

    protected static function request(string $uri, array $headers = []): Request
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return Request::create($uri, 'GET', [], [], [], $server);
    }
}
