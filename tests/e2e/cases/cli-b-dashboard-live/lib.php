<?php
// Shared by the flow: isolated manager state under the case directory and a
// runner that prints each command's stdout, stderr and exit code.
$pam = getenv('PAM_E2E_SELF') ?: PHP_BINARY;
putenv('PAM_MANAGER_STATE_DIR=' . __DIR__ . '/state');
putenv('PAM_MANAGER_RUNTIME_DIR=' . __DIR__ . '/rt');

function pam(string $pam, string ...$arguments): int
{
    echo preg_replace('/(127\.0\.0\.1):\d+/', '$1:PORT', '$ pam ' . implode(' ', $arguments)), "\n";
    $process = proc_open([$pam, ...$arguments], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    $code = proc_close($process);
    $output = preg_replace(['/"startedAtMillis":\d+/', '/"pid":\d+/', '/(127\.0\.0\.1):\d+/'], ['"startedAtMillis":<MS>', '"pid":<PID>', '$1:PORT'], $output);
    echo $output, 'stderr: ', preg_replace('/(127\.0\.0\.1):\d+/', '$1:PORT', $errors), "code={$code}\n\n";
    return $code;
}
