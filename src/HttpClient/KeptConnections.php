<?php

declare(strict_types=1);

namespace Nitromethane\HttpClient;

use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\Utils;
use Nitromethane\Coroutine\Context;
use Psr\Http\Message\RequestInterface;

/**
 * Connections of the worker's HTTP client, kept open from one request or job to the next.
 *
 * Laravel makes a Guzzle client for every call, and each opens a connection and closes it. A worker that makes a
 * thousand calls a second leaves as many closed connections behind, each of which keeps its port for a minute: the
 * kernel searches ever longer for a free one, and in the end there is none. A new connection is also a round trip, and
 * several with TLS.
 *
 * A curl_multi handle keeps the connection of its last call (an easy one alone does not on OpenSwoole, which makes a
 * multi handle for each curl_exec()). Here a call takes a handler whose last call went to the same scheme, host and
 * port, or makes one, and gives it back when it is done: no two calls use one at a time, and none waits for one. curl opens a new connection where the server has closed the kept one, and where the call asks for
 * another TLS verification or proxy.
 *
 * @internal
 */
final class KeptConnections
{
    /**
     * Options that leave something of the call behind in the handle, or belong to who makes the call.
     */
    private const array NOT_KEPT_WITH = ['curl', RequestOptions::CERT, RequestOptions::SSL_KEY];

    private static bool $enabled = true;

    private static float $idleTimeout = 15.0;

    private static int $maxIdle = 1000;

    /**
     * Handlers no call uses, the one given back longest ago first.
     *
     * @var array<int, array{origin: string, handler: CurlMultiHandler, since: float}>
     */
    private static array $idle = [];

    /**
     * Their keys by origin, the one given back last at the end.
     *
     * @var array<string, array<int, true>>
     */
    private static array $byOrigin = [];

    private static int $sequence = 0;

    /**
     * @param array{keep_alive?: bool, idle_timeout?: float|int, max_idle?: int} $config config/nitro.php's http_client
     */
    public static function configure(array $config): void
    {
        self::$enabled = (bool) ($config['keep_alive'] ?? true);
        self::$idleTimeout = (float) ($config['idle_timeout'] ?? 15.0);
        self::$maxIdle = (int) ($config['max_idle'] ?? 1000);
    }

    /**
     * The handler for one of Laravel's pending requests: null, for Guzzle's own, when connections are not kept.
     *
     * @return (callable(RequestInterface, array<string, mixed>): PromiseInterface)|null
     */
    public static function handler(): ?callable
    {
        if (!self::$enabled || !function_exists('curl_exec')) {
            return null;
        }

        $guzzles = null;

        return static function (RequestInterface $request, array $options) use (&$guzzles): PromiseInterface {
            if (self::keepsFor($options)) {
                return self::send($request, $options);
            }

            // one for all calls of the pending request: asynchronous ones share its curl_multi
            $guzzles ??= Utils::chooseHandler();

            return $guzzles($request, $options);
        };
    }

    /**
     * Closes the connections no call uses.
     */
    public static function close(): void
    {
        self::$idle = self::$byOrigin = [];
    }

    /**
     * @return array<string, int> how many are kept, by origin
     */
    public static function idle(): array
    {
        return array_map(count(...), self::$byOrigin);
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function keepsFor(array $options): bool
    {
        if (empty($options[RequestOptions::SYNCHRONOUS]) || !empty($options[RequestOptions::STREAM]) || Context::coroutineId() <= 0) {
            return false;
        }

        foreach (self::NOT_KEPT_WITH as $option) {
            if (!empty($options[$option])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function send(RequestInterface $request, array $options): PromiseInterface
    {
        $uri = $request->getUri();
        $origin = $uri->getScheme() . '://' . $uri->getHost() . ':' . $uri->getPort();

        $handler = self::take($origin) ?? new CurlMultiHandler();
        // a call that throws - in a callback of the application's - does not give its handler back
        $promise = $handler($request, $options);
        $promise->wait(false);
        self::giveBack($origin, $handler);

        return $promise;
    }

    private static function take(string $origin): ?CurlMultiHandler
    {
        $key = array_key_last(self::$byOrigin[$origin] ?? []);
        if ($key === null) {
            return null;
        }

        ['handler' => $handler, 'since' => $since] = self::$idle[$key];
        if (microtime(true) - $since > self::$idleTimeout) {
            // the last one given back: the others have been idle for longer
            self::dropExpired();

            return null;
        }

        self::forget($key, $origin);

        return $handler;
    }

    private static function giveBack(string $origin, CurlMultiHandler $handler): void
    {
        $key = self::$sequence++;
        self::$idle[$key] = ['origin' => $origin, 'handler' => $handler, 'since' => microtime(true)];
        self::$byOrigin[$origin][$key] = true;

        self::dropExpired();
    }

    private static function dropExpired(): void
    {
        $before = microtime(true) - self::$idleTimeout;

        while (($key = array_key_first(self::$idle)) !== null
            && (self::$idle[$key]['since'] < $before || count(self::$idle) > self::$maxIdle)) {
            self::forget($key, self::$idle[$key]['origin']);
        }
    }

    private static function forget(int $key, string $origin): void
    {
        unset(self::$idle[$key], self::$byOrigin[$origin][$key]);
        if (self::$byOrigin[$origin] === []) {
            unset(self::$byOrigin[$origin]);
        }
    }
}
