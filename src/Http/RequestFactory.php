<?php

declare(strict_types=1);

namespace Nitromethane\Http;

use Illuminate\Http\Request;
use Swoole\Http\Request as SwooleRequest;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * Laravel's request from the one the server received, without touching PHP's superglobals: they are one per process,
 * and a worker serves many requests at once.
 */
final class RequestFactory
{
    /**
     * @param array<string, mixed> $serverDefaults keys every request's $_SERVER starts from (SERVER_PORT, HTTPS)
     */
    public function __construct(private readonly array $serverDefaults = []) {}

    public function make(SwooleRequest $swoole): Request
    {
        $server = $this->server($swoole);
        $content = $swoole->rawContent();
        $content = $content === false ? '' : $content;

        $symfony = new SymfonyRequest(
            (array) ($swoole->get ?? []),
            (array) ($swoole->post ?? []),
            [],
            (array) ($swoole->cookie ?? []),
            (array) ($swoole->files ?? []),
            $server,
            $content,
        );

        // as createFromGlobals() does: a form body of a PUT, PATCH or DELETE is not in $_POST
        if ($content !== '' && $symfony->request->count() === 0
            && str_starts_with((string) $symfony->headers->get('CONTENT_TYPE', ''), 'application/x-www-form-urlencoded')
            && in_array(strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET')), ['PUT', 'DELETE', 'PATCH'], true)) {
            parse_str($content, $data);
            $symfony->request->replace($data);
        }

        return Request::createFromBase($symfony);
    }

    /**
     * @return array<string, mixed>
     */
    private function server(SwooleRequest $swoole): array
    {
        $server = $this->serverDefaults;

        foreach ((array) ($swoole->server ?? []) as $key => $value) {
            $server[strtoupper((string) $key)] = $value;
        }

        foreach ((array) ($swoole->header ?? []) as $name => $value) {
            $key = strtoupper(str_replace('-', '_', (string) $name));
            if ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $server[$key] = $value;
            }

            $server['HTTP_' . $key] = $value;
        }

        $query = (string) ($server['QUERY_STRING'] ?? '');
        $uri = (string) ($server['REQUEST_URI'] ?? '/');
        if ($query !== '' && !str_contains($uri, '?')) {
            $server['REQUEST_URI'] = $uri . '?' . $query;
        }

        $server['SCRIPT_NAME'] ??= '/index.php';
        $server['SCRIPT_FILENAME'] ??= ($server['DOCUMENT_ROOT'] ?? '') . '/index.php';
        $server['PHP_SELF'] ??= '/index.php';
        $server['REQUEST_TIME'] = (int) ($server['REQUEST_TIME'] ?? time());
        $server['REQUEST_TIME_FLOAT'] = (float) ($server['REQUEST_TIME_FLOAT'] ?? microtime(true));
        $server['SERVER_SOFTWARE'] ??= 'nitromethane';

        if (isset($server['HTTP_HOST'])) {
            $server['SERVER_NAME'] ??= explode(':', (string) $server['HTTP_HOST'])[0];
        }

        return $server;
    }
}
