<?php
// `pam top` against a stub control plane (started and stopped by PID here):
// text samples, JSON samples, an HTTP error and a schema error.
$pam = getenv('PAM_E2E_SELF') ?: PHP_BINARY;

function top(string $pam, int $port, array $arguments): void
{
    echo '$ pam top ', implode(' ', $arguments), "\n";
    $command = [$pam, 'top', "http://127.0.0.1:{$port}" . array_shift($arguments), ...$arguments];
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    $code = proc_close($process);
    $output = preg_replace(['/127\.0\.0\.1:\d+/', '/"sampledAtUnixMs":\d+/'], ['127.0.0.1:PORT', '"sampledAtUnixMs":<MS>'], $output);
    echo $output, 'stderr: ', preg_replace('/127\.0\.0\.1:\d+/', '127.0.0.1:PORT', $errors), "code={$code}\n\n";
}

$plane = proc_open([PHP_BINARY, __DIR__ . '/control-plane.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
$port = (int) trim((string) fgets($pipes[1]));
top($pam, $port, ['', '--iterations', '2', '--interval-ms', '5']);
top($pam, $port, ['/', '--iterations', '1', '--lag-warn-ms', '50']);
top($pam, $port, ['', '--json', '--iterations', '2', '--interval-ms', '5', '--lag-warn-ms', '20']);
top($pam, $port, ['/missing', '--iterations', '1']);
top($pam, $port, ['/broken', '--json', '--iterations', '1']);
proc_terminate($plane, SIGTERM);
proc_close($plane);
