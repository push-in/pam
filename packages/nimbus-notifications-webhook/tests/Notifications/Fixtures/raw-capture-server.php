<?php

declare(strict_types=1);

// One-request HTTP/1.1 server for the webhook header tests: listens on the address given after
// the output file, prints "ready", reads one request (head, then as many body bytes as its
// last Content-Length says, waiting at most 2 s for them), writes {"head": ..., "body": ...}
// as JSON to the output file and answers 204.

/** @var list<string> $argv */
[, $output, $address] = $argv;
$listener = stream_socket_server($address, $code, $message);
if ($listener === false) {
    fwrite(STDERR, "{$address}: {$message}\n");
    exit(1);
}
echo "ready\n";
$client = stream_socket_accept($listener, 10);
if ($client === false) {
    exit(1);
}
stream_set_timeout($client, 2);
$buffer = '';
while (($end = strpos($buffer, "\r\n\r\n")) === false) {
    $chunk = fread($client, 65536);
    if ($chunk === '' || $chunk === false) {
        exit(1);
    }
    $buffer .= $chunk;
}
$head = substr($buffer, 0, $end);
$length = preg_match_all('/^content-length:\s*(\d+)/mi', $head, $matches) > 0 ? (int) end($matches[1]) : 0;
$body = substr($buffer, $end + 4);
while (strlen($body) < $length) {
    $chunk = fread($client, 65536);
    if ($chunk === '' || $chunk === false) {
        break;
    }
    $body .= $chunk;
}
file_put_contents($output, json_encode(['head' => $head, 'body' => $body], JSON_THROW_ON_ERROR));
fwrite($client, "HTTP/1.1 204 No Content\r\nConnection: close\r\n\r\n");
fclose($client);
