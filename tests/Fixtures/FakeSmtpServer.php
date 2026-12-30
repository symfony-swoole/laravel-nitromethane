<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Fixtures;

use Closure;
use Nitromethane\Pool\Pools;
use Nitromethane\Testing\ConcurrentRequests;
use Swoole\Coroutine;

/**
 * Just enough SMTP, in coroutines of the test's own, to count the connections a test opens. Refuses any recipient
 * that begins with "refused".
 */
final class FakeSmtpServer
{
    public int $connections = 0;

    public int $delivered = 0;

    private readonly int $port;

    public function __construct()
    {
        // finds a free port; the server listens on it from inside serve(), where the socket yields
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($socket, false);
        $this->port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($socket);
    }

    public function port(): int
    {
        return $this->port;
    }

    /**
     * Serves while the callback runs, then lets go of the pooled connections so that the event loop can end.
     */
    public function serve(Closure $while): void
    {
        ConcurrentRequests::concurrently([function () use ($while): void {
            $done = false;
            $socket = stream_socket_server('tcp://127.0.0.1:' . $this->port);
            Coroutine::create(function () use ($socket, &$done): void {
                while (!$done) {
                    $connection = @stream_socket_accept($socket, 0.05);
                    if ($connection !== false) {
                        $this->connections++;
                        Coroutine::create(fn() => $this->talk($connection));
                    }
                }
            });

            try {
                $while();
            } finally {
                // the statistics stay for the test to read; the idle connections are closed
                Pools::close();
                $done = true;
            }
        }]);
    }

    /**
     * @param resource $connection
     */
    private function talk($connection): void
    {
        $data = false;
        fwrite($connection, "220 fake\r\n");
        while (($line = fgets($connection)) !== false) {
            if ($data) {
                if ($line === ".\r\n") {
                    $data = false;
                    \Nitromethane\Coroutine\Co::sleep(0.02);
                    $this->delivered++;
                    fwrite($connection, "250 queued\r\n");
                }

                continue;
            }

            $command = strtoupper(substr($line, 0, 4));
            if ($command === 'QUIT') {
                fwrite($connection, "221 bye\r\n");

                break;
            }

            $data = $command === 'DATA';
            fwrite($connection, match (true) {
                $data => "354 go on\r\n",
                str_contains($line, '<refused') => "550 no\r\n",
                default => "250 ok\r\n",
            });
        }

        fclose($connection);
    }
}
