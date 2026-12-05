<?php
// Shared by the process-manager flows: isolated manager state under the case
// directory, and a runner that prints each command's stdout, stderr and exit
// code (PIDs and ports masked; the e2e normalizer masks paths).
$pam = getenv('PAM_E2E_SELF') ?: PHP_BINARY;
putenv('PAM_MANAGER_STATE_DIR=' . __DIR__ . '/state');
putenv('PAM_MANAGER_RUNTIME_DIR=' . __DIR__ . '/rt');

function pam(string $pam, string ...$arguments): int
{
    $process = proc_open([$pam, ...$arguments], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    $mask = static fn (string $text): string => preg_replace(
        ["/^([^\t\n]+\t(?:online|stopped)\t)\d+\t/m", '/"pid":\d+/', '/127\.0\.0\.1:\d+/'],
        ['$1<PID>' . "\t", '"pid":<PID>', '127.0.0.1:<PORT>'],
        $text,
    );
    echo '$ pam ', implode(' ', $arguments), "\n", $mask($stdout);
    if ($stderr !== '') {
        echo "[stderr]\n", $mask($stderr);
    }
    echo "[exit {$code}]\n\n";
    return $code;
}

/** A free loopback port for the sample application. */
function free_port(): int
{
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
    fclose($server);
    return $port;
}
