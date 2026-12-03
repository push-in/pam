<?php

// self-update argument validation; every case fails before any download (the
// env file still points the release URLs at a closed local port).

$bin = is_link('/proc/self/exe') ? readlink('/proc/self/exe') : PHP_BINARY; // PHP_BINARY: macOS has no /proc

foreach ([
    ['self-update', '--bogus'],
    ['self-update', '1.2.3'],
    ['self-update', 'v1.2'],
    ['self-update', 'v01.2.3'],
    ['self-update', 'v1.2.3+build'],
    ['self-update', 'v1.2.3-rc..1'],
    ['self-update', 'v1.2.3', 'v1.2.4'],
    ['self-update', '--allow-downgrade'],
    ['self-update', '--check', '--allow-downgrade', 'v1.0.0'],
    ['self-update', 'v0.0.1'],
    ['self-update', '--check', 'v0.0.1'],
] as $argv) {
    $process = proc_open([$bin, ...$argv], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    // The installed version differs between builds.
    $err = preg_replace('/PAM v[0-9][0-9A-Za-z.-]*/', 'PAM v<VERSION>', $err);
    echo '$ pam ', implode(' ', $argv), "\n", $out, $err, "[exit {$code}]\n\n";
}
