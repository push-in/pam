<?php
// The application script gets the Composer autoload preloaded, and the adapter.
echo 'app: ', class_exists('Pam\Observability\Logger') ? 'logger' : 'no logger', "\n";

$runs = [
    'vendor/bin/runner' => [[PHP_BINARY, 'vendor/bin/runner'], []],
    'exec vendor/bin/runner' => [[PHP_BINARY, 'exec', 'vendor/bin/runner'], ['PAM_EXEC_ISOLATED' => '1']],
];
foreach ($runs as $name => [$command, $extra]) {
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__, $extra + getenv());
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    $status = proc_close($process);
    echo "== pam $name (exit $status)\n", $output;
}
