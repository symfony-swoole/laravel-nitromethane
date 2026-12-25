<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Nitromethane\Coroutine\Co;
use Nitromethane\Coroutine\Context;
use Nitromethane\HttpClient\KeptConnections;
use Nitromethane\Testing\ConcurrentRequests;
use Symfony\Component\Process\Process;

/**
 * Connections of Laravel's HTTP client, kept from one request to the next, against a server that numbers them.
 */
final class HttpClientTest extends FeatureTestCase
{
    /**
     * @var array{Process, Process}
     */
    private static array $servers;

    private static string $http;

    private static string $https;

    private static string $certificate;

    public static function setUpBeforeClass(): void
    {
        self::$certificate = (string) tempnam(sys_get_temp_dir(), 'nitro');
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $request = openssl_csr_new(['commonName' => '127.0.0.1'], $key);
        openssl_x509_export(openssl_csr_sign($request, null, $key, 1), $certificate);
        openssl_pkey_export($key, $exported);
        file_put_contents(self::$certificate, $certificate . $exported);

        $port = random_int(20000, 30000);
        self::$http = "http://127.0.0.1:{$port}";
        self::$https = 'https://127.0.0.1:' . $port + 1;
        self::$servers = [
            new Process([PHP_BINARY, __DIR__ . '/../Fixtures/http-server.php', (string) $port], timeout: null),
            new Process([PHP_BINARY, __DIR__ . '/../Fixtures/http-server.php', (string) ($port + 1), self::$certificate], timeout: null),
        ];

        foreach (self::$servers as $i => $server) {
            $server->start();
            for ($deadline = microtime(true) + 5; !($socket = @fsockopen('127.0.0.1', $port + $i)); usleep(20_000)) {
                self::assertLessThan($deadline, microtime(true), $server->getErrorOutput());
            }
            fclose($socket);
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$servers as $server) {
            $server->stop(0);
        }
        unlink(self::$certificate);
    }

    protected function tearDown(): void
    {
        KeptConnections::configure([]);
        parent::tearDown();
    }

    public function test_one_request_uses_the_connection_another_left(): void
    {
        $connections = $this->inTurn(4, static fn(): int => Http::get(self::$http . '/')->json('connection'));

        self::assertCount(1, array_unique($connections));
    }

    public function test_calls_at_the_same_time_have_connections_of_their_own(): void
    {
        [$first, $second] = $this->inOneCoroutine(static function (): array {
            $round = static fn(): array => Co::concurrent(array_map(
                static fn(int $i): \Closure => static fn(): array => Http::get(self::$http . "/wait/100?call={$i}")->json(),
                range(0, 7),
            ));

            return [$round(), $round()];
        });

        foreach ([$first, $second] as $answers) {
            self::assertCount(8, array_unique(array_column($answers, 'connection')));
            foreach ($answers as $i => $answer) {
                self::assertSame("/wait/100?call={$i}", $answer['path']);
            }
        }
        self::assertEqualsCanonicalizing(array_column($first, 'connection'), array_column($second, 'connection'));
    }

    public function test_nothing_of_a_call_is_seen_by_the_next(): void
    {
        [$first, $second] = $this->inTurn(2, static fn(int $i): array => $i === 0
            ? Http::withToken('secret')->withCookies(['a' => 'secret'], '127.0.0.1')->timeout(3)->post(self::$http . '/first', ['of' => 'secret'])->json()
            : Http::get(self::$http . '/second')->json());

        self::assertSame($first['connection'], $second['connection']);
        self::assertStringContainsString('secret', $first['head']);
        self::assertSame(['GET', '/second', ''], [$second['method'], $second['path'], $second['body']]);
        self::assertStringNotContainsString('secret', $second['head']);
    }

    public function test_a_connection_the_server_closed_is_replaced(): void
    {
        [$closed, $get, $closedAgain, $post] = $this->inTurn(4, static function (int $i): array {
            Co::sleep(0.05);

            return match ($i) {
                0, 2 => Http::get(self::$http . '/close')->json(),
                1 => Http::get(self::$http . '/')->json(),
                3 => Http::post(self::$http . '/', ['number' => 3])->json(),
            };
        });

        self::assertNotSame($closed['connection'], $get['connection']);
        self::assertNotSame($closedAgain['connection'], $post['connection']);
        self::assertSame('{"number":3}', $post['body']);
    }

    public function test_an_idle_connection_is_closed(): void
    {
        KeptConnections::configure(['idle_timeout' => 0.1]);

        [$connections, $idle] = $this->inOneCoroutine(static function (): array {
            $call = static fn(): int => Http::get(self::$http . '/')->json('connection');
            $connections = [$call(), $call()];
            Co::sleep(0.2);

            return [[...$connections, $call()], KeptConnections::idle()];
        });

        self::assertSame($connections[0], $connections[1]);
        self::assertNotSame($connections[1], $connections[2]);
        self::assertSame([1], array_values($idle));
    }

    public function test_no_more_than_max_idle_are_kept(): void
    {
        KeptConnections::configure(['max_idle' => 3]);

        $idle = $this->inOneCoroutine(static function (): array {
            Co::concurrent(array_fill(0, 8, static fn(): int => Http::get(self::$http . '/wait/50')->status()));

            return KeptConnections::idle();
        });

        self::assertSame([3], array_values($idle));
    }

    public function test_keeping_them_can_be_turned_off(): void
    {
        KeptConnections::configure(['keep_alive' => false]);

        self::assertCount(3, array_unique($this->inTurn(3, static fn(): int => Http::get(self::$http . '/')->json('connection'))));
    }

    public function test_a_connection_made_without_verification_is_not_used_by_a_call_that_verifies(): void
    {
        $connections = $this->inTurn(2, static fn(): int => Http::withoutVerifying()->get(self::$https . '/')->json('connection'));
        self::assertSame($connections[0], $connections[1], 'TLS connections are kept as well.');

        $this->expectException(ConnectionException::class);
        $this->inTurn(2, static fn(int $i): int => $i === 0
            ? Http::withoutVerifying()->get(self::$https . '/')->status()
            : Http::get(self::$https . '/')->status());
    }

    public function test_calls_with_curl_options_or_a_certificate_of_their_own_keep_nothing(): void
    {
        $idle = $this->inOneCoroutine(static function (): array {
            Http::withOptions(['curl' => [CURLOPT_TCP_NODELAY => true]])->get(self::$http . '/');
            Http::withoutVerifying()->withOptions(['cert' => self::$certificate, 'ssl_key' => self::$certificate])->get(self::$https . '/');

            return KeptConnections::idle();
        });

        self::assertSame([], $idle);
    }

    public function test_a_call_that_fails_or_throws_in_a_callback_does_not_disturb_others(): void
    {
        $answers = $this->inOneCoroutine(static fn(): array => Co::concurrent(array_map(
            static fn(int $i): \Closure => static function () use ($i): mixed {
                try {
                    return match ($i % 4) {
                        0 => Http::timeout(0.05)->get(self::$http . '/wait/300')->status(),
                        1 => Http::withOptions(['on_headers' => static fn() => throw new \RuntimeException('no')])->get(self::$http . '/')->status(),
                        2 => Http::get('http://127.0.0.1:1/')->status(),
                        3 => Http::withOptions(['on_stats' => static fn() => Co::sleep(0.02)])->get(self::$http . "/wait/30?{$i}")->json('path'),
                    };
                } catch (\Throwable) {
                    return 'failed';
                }
            },
            range(0, 39),
        )));

        foreach ($answers as $i => $answer) {
            self::assertSame($i % 4 === 3 ? "/wait/30?{$i}" : 'failed', $answer);
        }
    }

    public function test_pools_streams_and_fakes_work_as_without_it(): void
    {
        $this->inOneCoroutine(static function (): void {
            $pooled = Http::pool(static fn($pool): array => [
                $pool->as('a')->get(self::$http . '/wait/50?a'),
                $pool->as('b')->get(self::$http . '/wait/50?b'),
            ]);
            self::assertSame(['/wait/50?a', '/wait/50?b'], [$pooled['a']->json('path'), $pooled['b']->json('path')]);
            self::assertSame('/later', Http::async()->get(self::$http . '/later')->wait()->json('path'));
            self::assertSame([], KeptConnections::idle());

            Http::fake(['*' => Http::response(['faked' => true])]);
            self::assertTrue(Http::get(self::$http . '/')->json('faked'));
        });
    }

    /**
     * @template T
     * @param \Closure(): T $callback
     * @return T
     */
    private function inOneCoroutine(\Closure $callback): mixed
    {
        return ConcurrentRequests::concurrently([$callback])[0];
    }

    /**
     * Runs the callback so many times, one after the other, each in a scope of its own.
     *
     * @template T
     * @param \Closure(int): T $callback
     * @return list<T>
     */
    private function inTurn(int $times, \Closure $callback): array
    {
        return $this->inOneCoroutine(static fn(): array => array_map(
            static fn(int $i): mixed => Context::run(static fn(): mixed => $callback($i)),
            range(0, $times - 1),
        ));
    }
}
