<?php

declare(strict_types=1);

namespace Nitromethane\Http;

use Swoole\Http\Request as SwooleRequest;

/**
 * One line per request in the format of Apache's mod_log_config: %h (client), %t (time), %r (request line), %>s
 * (status), %b (body bytes, - for none), %D (microseconds taken), %{Name}i (a request header). Written to the server's
 * standard error, which nitro:start passes through.
 */
final class AccessLog
{
    /**
     * @var resource
     */
    private $stream;

    /**
     * @param resource|null $stream
     */
    public function __construct(private readonly string $format = '%h "%r" %>s %b %Dus', $stream = null)
    {
        $this->stream = $stream ?? STDERR;
    }

    public function write(SwooleRequest $request, int $status, int $bytes, int $startedNanoseconds): void
    {
        $server = (array) ($request->server ?? []);
        $headers = (array) ($request->header ?? []);
        $query = isset($server['query_string']) && $server['query_string'] !== '' ? '?' . $server['query_string'] : '';

        $line = preg_replace_callback(
            '/%(?:\{([^}]+)\}i|>s|[htrbD])/',
            static fn(array $match): string => match ($match[0]) {
                '%h' => (string) ($server['remote_addr'] ?? '-'),
                '%t' => '[' . date('d/M/Y:H:i:s O') . ']',
                '%r' => sprintf(
                    '%s %s%s %s',
                    $server['request_method'] ?? 'GET',
                    $server['request_uri'] ?? '/',
                    $query,
                    $server['server_protocol'] ?? 'HTTP/1.1',
                ),
                '%>s' => (string) $status,
                '%b' => $bytes > 0 ? (string) $bytes : '-',
                '%D' => (string) intdiv(hrtime(true) - $startedNanoseconds, 1000),
                default => (string) ($headers[strtolower($match[1] ?? '')] ?? '-'),
            },
            $this->format,
        );

        fwrite($this->stream, $line . "\n");
    }
}
