<?php

declare(strict_types=1);

// HTTP/1.1 test server with keep-alive, for LocalHttpServer. Listens on every
// `tcp://host:port` argument after the log file, writes "ready" to stdout, and logs
// "<local address> <method> <target>" per request. `/status/<code>` answers that code,
// `/hang` never answers and `/close…` closes the connection after answering 200 "ok", the
// answer every other request gets.

/** @var list<string> $argv */
$log = $argv[1];
$listeners = [];
foreach (array_slice($argv, 2) as $address) {
    $listener = stream_socket_server($address, $code, $message);
    if ($listener === false) {
        fwrite(STDERR, "{$address}: {$message}\n");
        exit(1);
    }
    $listeners[] = $listener;
}
echo "ready\n";
$clients = [];
$buffers = [];
while (true) {
    $read = [...$listeners, ...$clients];
    $write = $except = null;
    if (stream_select($read, $write, $except, null) === false) {
        exit(1);
    }
    foreach ($read as $stream) {
        if (in_array($stream, $listeners, true)) {
            $client = @stream_socket_accept($stream, 0);
            if ($client !== false) {
                $clients[(int) $client] = $client;
                $buffers[(int) $client] = '';
            }
            continue;
        }
        $chunk = fread($stream, 65536);
        if ($chunk === '' || $chunk === false) {
            unset($clients[(int) $stream], $buffers[(int) $stream]);
            fclose($stream);
            continue;
        }
        $buffers[(int) $stream] .= $chunk;
        while (($end = strpos($buffers[(int) $stream], "\r\n\r\n")) !== false) {
            $head = substr($buffers[(int) $stream], 0, $end);
            $length = preg_match('/^content-length:\s*(\d+)/mi', $head, $match) === 1 ? (int) $match[1] : 0;
            if (strlen($buffers[(int) $stream]) < $end + 4 + $length) {
                break;
            }
            $buffers[(int) $stream] = substr($buffers[(int) $stream], $end + 4 + $length);
            [$method, $target] = explode(' ', strtok($head, "\r\n") ?: '- -') + [1 => '-'];
            $local = (string) stream_socket_get_name($stream, false);
            file_put_contents($log, substr($local, 0, (int) strrpos($local, ':')) . " {$method} {$target}\n", FILE_APPEND);
            if ($target === '/hang') {
                continue;
            }
            $status = preg_match('#^/status/(\d{3})$#', $target, $match) === 1 ? (int) $match[1] : 200;
            if (str_starts_with($target, '/close')) {
                fwrite($stream, "HTTP/1.1 200 Test\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
                unset($clients[(int) $stream], $buffers[(int) $stream]);
                fclose($stream);
                continue 2;
            }
            fwrite($stream, "HTTP/1.1 {$status} Test\r\nContent-Length: 2\r\n\r\nok");
        }
    }
}
