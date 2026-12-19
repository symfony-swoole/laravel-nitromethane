<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Server;

use Nitromethane\Coroutine\Engine;
use Nitromethane\Server\ServerState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The server process, as nitro:start runs it, serving the fixture application over HTTP.
 */
final class ServerTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/app';

    private static ?Process $server = null;

    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        if (Engine::detect() === null) {
            self::markTestSkipped('Neither OpenSwoole nor Swoole is loaded.');
        }

        self::$port = random_int(20000, 40000);
        $state = sys_get_temp_dir() . '/nitro-server-test-' . self::$port . '.json';

        (new ServerState(realpath(self::APP), realpath(__DIR__ . '/../../vendor/autoload.php'), [
            'host' => '127.0.0.1',
            'coroutines' => true,
            'max_concurrent_requests' => 64,
            'tables' => ['votes:100' => ['count' => 'int']],
            'cache' => ['rows' => 100, 'bytes' => 1000],
            'port' => self::$port,
            'workers' => 2,
            'task_workers' => 2,
            'pid_file' => sys_get_temp_dir() . '/nitro-server-test-' . self::$port . '.pid',
            'log_file' => '',
            'static_files' => ['enabled' => true, 'root' => realpath(self::APP . '/public')],
        ]))->write($state);

        self::$server = new Process([PHP_BINARY, __DIR__ . '/../../bin/nitro-server', $state]);
        self::$server->start();

        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline) {
            if (self::$server->isRunning() && @fsockopen('127.0.0.1', self::$port, timeout: 0.2)) {
                // the port is open once the master listens; the workers boot right after
                usleep(500_000);

                return;
            }

            usleep(100_000);
        }

        self::fail("The server did not start:\n" . self::$server->getOutput() . self::$server->getErrorOutput());
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server?->isRunning()) {
            self::$server->signal(SIGTERM);
            self::$server->wait();
        }
    }

    public function test_concurrent_requests_each_see_their_own_state_and_run_at_the_same_time(): void
    {
        $paths = [];
        foreach (range(1, 12) as $i) {
            $paths[$i] = sprintf('/echo/v%d?q=v%d&sleep=%.2f', $i, $i, 0.1 + ($i % 4) / 20);
        }

        $started = microtime(true);
        $responses = $this->concurrently($paths);
        $seconds = microtime(true) - $started;

        foreach ($responses as $i => $response) {
            self::assertSame(200, $response['status'], $response['body']);
            $after = json_decode($response['body'], true)['after'];
            self::assertSame("v{$i}", $after['route']);
            self::assertSame("v{$i}", $after['query']);
            self::assertSame("v{$i}", $after['current_route']);
        }

        self::assertLessThan(1.0, $seconds, 'Twelve requests waiting up to 0.25 s each on two workers ran concurrently.');
    }

    public function test_static_files_are_served_and_php_files_and_paths_outside_public_are_not(): void
    {
        $css = $this->request('GET', '/app.css');
        self::assertSame(200, $css['status']);
        self::assertSame("body{}\n", $css['body']);
        self::assertStringStartsWith('text/css', $css['headers']['content-type'] ?? '');

        $php = $this->request('GET', '/index.php');
        self::assertStringNotContainsString('never served', $php['body']);

        $outside = $this->request('GET', '/../composer.json');
        self::assertStringNotContainsString('fixture-app', $outside['body']);
    }

    public function test_a_streamed_response_arrives_whole(): void
    {
        $response = $this->request('GET', '/stream');

        self::assertSame(200, $response['status']);
        self::assertSame("one\ntwo\nthree\n", $response['body']);
    }

    public function test_a_file_download(): void
    {
        $response = $this->request('GET', '/download');

        self::assertSame(200, $response['status']);
        self::assertSame("body{}\n", $response['body']);
        self::assertStringContainsString('styles.css', $response['headers']['content-disposition'] ?? '');
    }

    public function test_bodies_forms_json_uploads_and_cookies_reach_the_application(): void
    {
        $form = json_decode($this->request('POST', '/echo-body', ['a' => '1', 'b' => ['x', 'y']], cookies: 'plain=crumb')['body'], true);
        self::assertSame(['a' => '1', 'b' => ['x', 'y']], $form['input']);
        self::assertSame('POST', $form['method']);

        $put = json_decode($this->request('PUT', '/echo-body', 'a=1&c=3', ['Content-Type: application/x-www-form-urlencoded'])['body'], true);
        self::assertSame(['a' => '1', 'c' => '3'], $put['input']);
        self::assertSame('PUT', $put['method']);

        $json = json_decode($this->request('POST', '/echo-body', '{"n":42}', ['Content-Type: application/json'])['body'], true);
        self::assertSame(['n' => 42], $json['input']);
        self::assertTrue($json['json']);

        $file = tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($file, str_repeat('x', 1234));
        $upload = json_decode($this->request('POST', '/echo-body', ['doc' => new \CURLFile($file, 'text/plain', 'doc.txt')])['body'], true);
        unlink($file);
        self::assertSame(['doc' => ['name' => 'doc.txt', 'size' => 1234, 'valid' => true]], $upload['files']);
    }

    public function test_a_compressed_response_varies_by_accept_encoding(): void
    {
        $response = $this->request('GET', '/echo/compressed?q=compressed&sleep=0', headers: ['Accept-Encoding: gzip']);

        self::assertSame(200, $response['status']);
        self::assertSame('gzip', $response['headers']['content-encoding'] ?? null);
        self::assertStringContainsString('Accept-Encoding', $response['headers']['vary'] ?? '');
    }

    public function test_a_head_request_has_no_body(): void
    {
        $response = $this->request('HEAD', '/');

        self::assertSame(200, $response['status']);
        self::assertSame('', $response['body']);
    }

    public function test_tasks_run_in_task_workers(): void
    {
        $response = json_decode($this->request('GET', '/tasks')['body'], true);

        self::assertSame(42, $response['tasks']['b']);
        self::assertIsInt($response['tasks']['a']);
        self::assertNotSame($response['worker'], $response['tasks']['a']);
    }

    public function test_the_nitro_queue_runs_jobs_in_task_workers_and_the_nitro_cache_is_shared_by_workers(): void
    {
        $value = uniqid('job', true);
        $this->request('GET', '/queue/' . $value);

        $deadline = microtime(true) + 5;
        do {
            usleep(50_000);
            $cached = json_decode($this->request('GET', '/cache/queued')['body'], true)['value'];
        } while ($cached !== $value && microtime(true) < $deadline);

        self::assertSame($value, $cached);
    }

    public function test_tables_are_shared_by_every_worker(): void
    {
        $counts = array_map(
            static fn(array $response): int => json_decode($response['body'], true)['count'],
            $this->concurrently(array_fill(0, 10, '/table')),
        );

        sort($counts);
        self::assertSame(10, max($counts) - min($counts) + 1, 'Ten increments of one counter, whichever worker served them.');
    }

    /**
     * @param array<array-key, string> $paths
     * @return array<array-key, array{status: int, body: string}>
     */
    private function concurrently(array $paths): array
    {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($paths as $key => $path) {
            $handles[$key] = curl_init($this->url($path));
            curl_setopt_array($handles[$key], [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
            curl_multi_add_handle($multi, $handles[$key]);
        }

        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 0.1);
            }
        } while ($running && $status === CURLM_OK);

        $responses = [];
        foreach ($handles as $key => $handle) {
            $responses[$key] = [
                'status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
                'body' => (string) curl_multi_getcontent($handle),
            ];
            curl_multi_remove_handle($multi, $handle);
        }

        curl_multi_close($multi);

        return $responses;
    }

    /**
     * @param array<string, mixed>|string|null $body
     * @param list<string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function request(string $method, string $path, array|string|null $body = null, array $headers = [], string $cookies = ''): array
    {
        $responseHeaders = [];
        $curl = curl_init($this->url($path));
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PATH_AS_IS => true,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
        ]);

        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, is_array($body) && !$this->hasFile($body) ? http_build_query($body) : $body);
        }

        if ($cookies !== '') {
            curl_setopt($curl, CURLOPT_COOKIE, $cookies);
        }

        $content = (string) curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        return ['status' => $status, 'body' => $content, 'headers' => $responseHeaders];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function hasFile(array $body): bool
    {
        foreach ($body as $value) {
            if ($value instanceof \CURLFile) {
                return true;
            }
        }

        return false;
    }

    private function url(string $path): string
    {
        return sprintf('http://127.0.0.1:%d%s', self::$port, $path);
    }
}
