<?php
// dashboard:start / status / stop and the live dashboard HTTP contract
// (authentication, methods, routes). pamd is stopped at the end.
require __DIR__ . '/lib.php';

function http(int $port, string $request): void
{
    $socket = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 5);
    if ($socket === false) {
        echo "connect failed: {$error}\n\n";
        return;
    }
    fwrite($socket, $request);
    stream_set_timeout($socket, 5);
    $response = (string) stream_get_contents($socket);
    fclose($socket);
    [$head, $body] = array_pad(explode("\r\n\r\n", $response, 2), 2, '');
    echo strtok($head, "\r\n"), "\n";
    foreach (explode("\r\n", $head) as $line) {
        if (preg_match('/^(WWW-Authenticate|Allow|Content-Type|Cache-Control):/i', $line)) {
            echo $line, "\n";
        }
    }
    if (str_starts_with($body, '<!doctype html>')) {
        echo 'html live=', var_export(str_contains($body, 'Live local view'), true),
            ' empty=', var_export(str_contains($body, 'No managed applications yet'), true), "\n\n";
    } else {
        echo $body, "\n\n";
    }
}

$token = '0123456789abcdef0123456789abcdef';
file_put_contents(__DIR__ . '/token', "{$token}\n");
chmod(__DIR__ . '/token', 0644);
$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);

pam($pam, 'dashboard:start');
pam($pam, 'dashboard:start', '--token-file', 'token', '--listen', '0.0.0.0:9615');
pam($pam, 'dashboard:start', '--token-file', 'token', '--listen', 'localhost');
pam($pam, 'dashboard:start', '--token-file', 'missing-token');
pam($pam, 'dashboard:start', '--token-file', 'token');
chmod(__DIR__ . '/token', 0600);
if (pam($pam, 'dashboard:start', '--token-file', 'token', '--listen', "127.0.0.1:{$port}", '--json') === 0) {
    pam($pam, 'dashboard:status');
    pam($pam, 'dashboard:start', '--token-file', 'token', '--listen', "127.0.0.1:{$port}");
    http($port, "GET / HTTP/1.1\r\nHost: x\r\n\r\n");
    http($port, "GET /health HTTP/1.1\r\nAuthorization: Basic " . base64_encode("pam:{$token}") . "\r\n\r\n");
    http($port, "GET / HTTP/1.1\r\nauthorization: Bearer {$token}\r\n\r\n");
    http($port, "GET / HTTP/1.1\r\nAuthorization: Bearer wrong{$token}\r\n\r\n");
    http($port, "POST / HTTP/1.1\r\nAuthorization: Bearer {$token}\r\n\r\n");
    http($port, "GET /nope HTTP/1.1\r\nAuthorization: Bearer {$token}\r\n\r\n");
    http($port, "GET / HTTP/1.0\r\nAuthorization: Bearer {$token}\r\n\r\n");
    pam($pam, 'dashboard:stop', '--json');
}
pam($pam, 'dashboard:status', '--json');
pam($pam, 'daemon', 'stop');
