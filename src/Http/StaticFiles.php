<?php

declare(strict_types=1);

namespace Nitromethane\Http;

use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;

/**
 * Serves the files of the public directory before a request reaches Laravel: what a web server in front of PHP-FPM
 * would do. PHP files are never served, and nothing outside the directory is reachable.
 */
final class StaticFiles
{
    private const array MIME_TYPES = [
        'css' => 'text/css',
        'js' => 'text/javascript',
        'mjs' => 'text/javascript',
        'map' => 'application/json',
        'json' => 'application/json',
        'html' => 'text/html; charset=utf-8',
        'htm' => 'text/html; charset=utf-8',
        'txt' => 'text/plain; charset=utf-8',
        'xml' => 'application/xml',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'eot' => 'application/vnd.ms-fontobject',
        'pdf' => 'application/pdf',
        'zip' => 'application/zip',
        'wasm' => 'application/wasm',
        'webmanifest' => 'application/manifest+json',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mp3' => 'audio/mpeg',
        'csv' => 'text/csv',
    ];

    private readonly string $root;

    /**
     * @param array<string, string> $mimeTypes by extension, added to and overriding the built-in ones
     * @param array<string, string> $headers sent with every file
     */
    public function __construct(
        string $root,
        private readonly array $mimeTypes = [],
        private readonly array $headers = [],
    ) {
        $this->root = rtrim((string) (realpath($root) ?: $root), '/');
    }

    /**
     * Sends the file the request asks for, if there is one.
     */
    public function serve(SwooleRequest $request, SwooleResponse $response): bool
    {
        $method = strtoupper((string) ($request->server['request_method'] ?? 'GET'));
        if ($method !== 'GET' && $method !== 'HEAD') {
            return false;
        }

        $path = $this->path(rawurldecode((string) ($request->server['request_uri'] ?? '/')));
        if ($path === null) {
            return false;
        }

        $response->status(200);
        $response->header('Content-Type', $this->mimeType($path));
        $response->header('Last-Modified', gmdate('D, d M Y H:i:s', (int) filemtime($path)) . ' GMT');
        foreach ($this->headers as $name => $value) {
            $response->header($name, $value);
        }

        if ($method === 'HEAD') {
            $response->header('Content-Length', (string) filesize($path));
            $response->end();

            return true;
        }

        $response->sendfile($path);

        return true;
    }

    private function path(string $uri): ?string
    {
        if ($uri === '/' || str_contains($uri, "\0") || str_contains($uri, '..')) {
            return null;
        }

        $candidate = realpath($this->root . '/' . ltrim($uri, '/'));
        if ($candidate === false || !is_file($candidate) || !str_starts_with($candidate, $this->root . '/')) {
            return null;
        }

        $extension = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
        if (in_array($extension, ['php', 'phtml', 'phar'], true) || str_starts_with(basename($candidate), '.')) {
            return null;
        }

        return $candidate;
    }

    private function mimeType(string $path): string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return $this->mimeTypes[$extension]
            ?? self::MIME_TYPES[$extension]
            ?? (function_exists('mime_content_type') ? (mime_content_type($path) ?: null) : null)
            ?? 'application/octet-stream';
    }
}
