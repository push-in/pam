<?php

declare(strict_types=1);

// A protocol server for the worker-exception-* cases: every command line gets
// a two-line reply. It writes its port to fake.port once it listens.
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(STDERR, "fake server: {$error}\n");
    exit(1);
}
file_put_contents(__DIR__ . '/fake.port.tmp', (string) parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT));
rename(__DIR__ . '/fake.port.tmp', __DIR__ . '/fake.port');
$clients = [];
while (true) {
    $read = [$server, ...$clients];
    $write = $except = null;
    if (stream_select($read, $write, $except, null) === false) {
        exit(1);
    }
    foreach ($read as $socket) {
        if ($socket === $server) {
            $clients[] = stream_socket_accept($server);
            continue;
        }
        $line = fgets($socket);
        if ($line === false) {
            fclose($socket);
            $clients = array_values(array_filter($clients, static fn ($client): bool => $client !== $socket));
            continue;
        }
        $command = trim($line);
        fwrite($socket, "{$command}-part1\n{$command}-part2\n");
    }
}
