<?php
// A stub PAM control plane: /metrics (Prometheus text) and /diagnostics (JSON),
// one response per connection. Prints its port, exits after 30 s idle.
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(STDERR, "cannot listen: {$error}\n");
    exit(1);
}
echo substr(strrchr(stream_socket_get_name($server, false), ':'), 1), "\n";
$metrics = "# HELP pam_cluster_ready Cluster readiness\n"
    . "pam_cluster_ready 1\n"
    . "pam_cluster_workers 2\n"
    . "pam_http_requests_total 42\n"
    . "pam_worker_event_loop_lag_seconds{worker=\"1\",generation=\"1\",pid=\"101\",pool=\"default\"} 0.000250\n"
    . "pam_worker_event_loop_lag_seconds{worker=\"2\",generation=\"1\",pid=\"102\",pool=\"default\"} 0.025\n"
    . "other_metric 7\n"
    . "pam_php_bare_line\r\n";
$diagnostics = '{"schemaVersion":1,"surfaceCode":1,"resultCode":1,"generation":3,"desiredWorkers":2,"readyWorkers":2,"workers":['
    . '{"workerId":1,"generation":3,"pid":101,"pool":"default","lifecycleCode":2,"resultCode":1,"currentLagMicros":250,"maxLagMicros":900,"averageLagMicros":120,"lagSampleCount":8},'
    . '{"workerId":2,"generation":3,"pid":102,"pool":"default","lifecycleCode":3,"resultCode":2,"currentLagMicros":25000,"maxLagMicros":30000,"averageLagMicros":0,"lagSampleCount":0}]}';
while (true) {
    $connection = @stream_socket_accept($server, 30);
    if ($connection === false) {
        exit(0);
    }
    stream_set_timeout($connection, 5);
    $request = '';
    while (!str_contains($request, "\r\n\r\n") && strlen($request) < 16384) {
        $chunk = fread($connection, 4096);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $request .= $chunk;
    }
    $path = explode(' ', $request)[1] ?? '/';
    [$status, $body] = match ($path) {
        '/metrics' => ['200 OK', $metrics],
        '/diagnostics' => ['200 OK', $diagnostics],
        '/broken/diagnostics' => ['200 OK', '{"schemaVersion":2,"surfaceCode":1,"resultCode":1,"generation":1,"desiredWorkers":0,"readyWorkers":0,"workers":[]}'],
        default => ['404 Not Found', "missing\n"],
    };
    fwrite($connection, "HTTP/1.1 {$status}\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n{$body}");
    fclose($connection);
}
