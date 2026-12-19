<?php

declare(strict_types=1);

namespace Nitromethane\Http;

use Closure;
use Swoole\Http\Response as SwooleResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sends Laravel's response through the server's.
 *
 * A file is sent by the server itself (sendfile), a streamed response chunk by chunk as it echoes - the output
 * buffer is the coroutine's own, OpenSwoole and Swoole keep one per coroutine - and any other body in pieces no larger
 * than the server's output buffer.
 */
final class ResponseEmitter
{
    /**
     * @param bool $compression whether the server compresses bodies for clients that accept it (http_compression)
     */
    public function __construct(
        private readonly int $chunkSize = 1024 * 1024,
        private readonly bool $compression = false,
    ) {}

    public function emit(Response $response, SwooleResponse $swoole, bool $head = false): void
    {
        if ($this->compression && !$response instanceof BinaryFileResponse) {
            // the body differs by the request's Accept-Encoding: a cache in front must keep the two apart
            $response->setVary('Accept-Encoding', false);
        }

        $this->headers($response, $swoole);

        if ($head) {
            $swoole->end();

            return;
        }

        match (true) {
            $response instanceof BinaryFileResponse => $this->file($response, $swoole),
            $response instanceof StreamedResponse => $this->stream($response, $swoole),
            default => $this->content((string) $response->getContent(), $swoole),
        };
    }

    private function headers(Response $response, SwooleResponse $swoole): void
    {
        $swoole->status($response->getStatusCode(), $this->reason($response));

        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            if (strcasecmp($name, 'Content-Length') === 0 && !$response instanceof BinaryFileResponse) {
                // the server computes it for the body it sends
                continue;
            }

            foreach ($values as $value) {
                $swoole->header($name, (string) $value);
            }
        }

        foreach ($response->headers->getCookies() as $cookie) {
            $swoole->rawcookie(
                $cookie->getName(),
                $cookie->isRaw() ? (string) $cookie->getValue() : rawurlencode((string) $cookie->getValue()),
                $cookie->getExpiresTime(),
                $cookie->getPath(),
                (string) $cookie->getDomain(),
                $cookie->isSecure(),
                $cookie->isHttpOnly(),
                (string) $cookie->getSameSite(),
            );
        }
    }

    private function content(string $content, SwooleResponse $swoole): void
    {
        $length = strlen($content);
        if ($length <= $this->chunkSize) {
            $swoole->end($content);

            return;
        }

        for ($offset = 0; $offset < $length; $offset += $this->chunkSize) {
            $swoole->write(substr($content, $offset, $this->chunkSize));
        }

        $swoole->end();
    }

    private function stream(StreamedResponse $response, SwooleResponse $swoole): void
    {
        ob_start(static function (string $buffer) use ($swoole): string {
            if ($buffer !== '') {
                $swoole->write($buffer);
            }

            return '';
        }, 1);

        try {
            $response->sendContent();
        } finally {
            ob_end_flush();
        }

        $swoole->end();
    }

    private function file(BinaryFileResponse $response, SwooleResponse $swoole): void
    {
        $file = $response->getFile();
        [$offset, $length] = Closure::bind(
            static fn(BinaryFileResponse $response): array => [$response->offset, $response->maxlen],
            null,
            BinaryFileResponse::class,
        )($response);

        $size = $file->getSize();
        if ($response->getStatusCode() >= 300 || $size === 0 || $offset >= $size) {
            $swoole->end();
        } else {
            $swoole->sendfile($file->getPathname(), $offset, $length > 0 ? $length : 0);
        }

        $deleteAfterSend = Closure::bind(
            static fn(BinaryFileResponse $response): bool => $response->deleteFileAfterSend,
            null,
            BinaryFileResponse::class,
        )($response);

        if ($deleteAfterSend && is_file($file->getPathname())) {
            unlink($file->getPathname());
        }
    }

    private function reason(Response $response): string
    {
        return Response::$statusTexts[$response->getStatusCode()] ?? 'Unknown';
    }
}
