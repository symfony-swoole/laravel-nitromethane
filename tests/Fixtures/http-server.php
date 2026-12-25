<?php

declare(strict_types=1);

// An HTTP server that keeps connections open and says which one a request came in on:
//     php http-server.php <port> [<certificate and key, for TLS>]
// /wait/<ms> answers after that long, /close answers and then closes the connection without having said so.

[, $port, $certificate] = [...$argv, null];
$context = stream_context_create($certificate === null ? [] : ['ssl' => ['local_cert' => $certificate, 'verify_peer' => false]]);
$server = stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context)
    ?: throw new RuntimeException($error);

$connections = $read = $due = [];
$opened = 0;

while (true) {
    $ready = [$server, ...array_values($connections)];
    $none = null;
    stream_select($ready, $none, $none, 0, 5000);

    foreach ($ready as $stream) {
        if ($stream === $server) {
            $connection = stream_socket_accept($server);
            if ($certificate !== null && !@stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
                fclose($connection);

                continue;
            }

            $connections[++$opened] = $connection;
            $read[$opened] = '';

            continue;
        }

        $id = array_search($stream, $connections, true);
        $read[$id] .= $data = (string) fread($stream, 65536);
        if ($data === '' && feof($stream)) {
            fclose($stream);
            unset($connections[$id], $read[$id], $due[$id]);

            continue;
        }

        [$head, $body] = [...explode("\r\n\r\n", $read[$id], 2), null];
        $length = preg_match('/^content-length: (\d+)/mi', $head, $match) === 1 ? (int) $match[1] : 0;
        if ($body === null || strlen($body) < $length) {
            continue;
        }

        [$method, $path] = explode(' ', $head);
        $wait = preg_match('~^/wait/(\d+)~', $path, $match) === 1 ? (int) $match[1] / 1000 : 0;
        $due[$id] = [microtime(true) + $wait, $path, json_encode(['connection' => $id, 'method' => $method, 'path' => $path, 'head' => $head, 'body' => $body])];
        $read[$id] = '';
    }

    foreach ($due as $id => [$at, $path, $answer]) {
        if ($at <= microtime(true)) {
            fwrite($connections[$id], "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($answer) . "\r\n\r\n" . $answer);
            unset($due[$id]);
            if ($path === '/close') {
                fclose($connections[$id]);
                unset($connections[$id], $read[$id]);
            }
        }
    }
}
