<?php
// `pam benchmark` against a local responder (started and stopped by PID here),
// then against a closed port. Only the deterministic lines are printed.
$pam = getenv('PAM_E2E_SELF') ?: PHP_BINARY;

function benchmark(string $pam, string $url, string $requests): void
{
    $process = proc_open([$pam, 'benchmark', $url, '--requests', $requests, '--concurrency', '4'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    $code = proc_close($process);
    foreach (explode("\n", $output) as $line) {
        if (preg_match('/HTTP BENCHMARK|Requests|Successful|Failed|^─|Latency p\d\d +\d+\.\d{3} ms$|Throughput \/ sec +\d+\.\d\d$/', $line)) {
            echo preg_replace(['/127\.0\.0\.1:\d+/', '/(Latency p\d\d) +\d+\.\d{3} ms$/', '/(Throughput \/ sec) +\d+\.\d\d$/'], ['127.0.0.1:PORT', '$1 <LATENCY>', '$1 <RATE>'], $line), "\n";
        }
    }
    echo "stderr=", json_encode($errors), "\ncode={$code}\n";
}

$responder = proc_open([PHP_BINARY, __DIR__ . '/responder.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
$port = (int) trim((string) fgets($pipes[1]));
benchmark($pam, "http://127.0.0.1:{$port}/hello", '40');
proc_terminate($responder, SIGTERM);
proc_close($responder);

$probe = stream_socket_server('tcp://127.0.0.1:0');
$closed = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
benchmark($pam, "http://127.0.0.1:{$closed}/", '3');
