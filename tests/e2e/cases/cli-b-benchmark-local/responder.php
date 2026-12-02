<?php
// A tiny HTTP/1.1 responder: one response per connection, then close.
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(STDERR, "cannot listen: {$error}\n");
    exit(1);
}
echo substr(strrchr(stream_socket_get_name($server, false), ':'), 1), "\n";
while (true) {
    $connection = @stream_socket_accept($server, 30);
    if ($connection === false) {
        exit(0);
    }
    // Read the whole request head (clients may send it in several writes).
    $head = '';
    while (!str_contains($head, "\r\n\r\n") && strlen($head) < 65536) {
        $chunk = fread($connection, 4096);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $head .= $chunk;
    }
    fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
    fclose($connection);
}
