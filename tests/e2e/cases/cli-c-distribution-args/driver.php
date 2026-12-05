<?php

// Argument errors of distribution:sign, distribution:verify and
// distribution:desktop-report.

$bin = is_link('/proc/self/exe') ? readlink('/proc/self/exe') : PHP_BINARY; // PHP_BINARY: macOS has no /proc

foreach ([
    ['distribution:sign'],
    ['distribution:sign', 'draft.json'],
    ['distribution:sign', 'draft.json', '--key'],
    ['distribution:sign', 'draft.json', '--key', 'a', '--key', 'b'],
    ['distribution:sign', 'draft.json', '--bogus', 'x'],
    ['distribution:sign', 'draft.json', '--key', 'k'],
    ['distribution:sign', 'draft.json', '--output', 'o'],
    ['distribution:sign', 'draft.json', '--key', 'k', '--output', 'draft.json'],
    ['distribution:sign', 'draft.json', '--key', 'k', '--output', 'k'],
    ['distribution:sign', 'missing.json', '--key', 'k', '--output', 'out.json'],
    ['distribution:verify'],
    ['distribution:verify', 'a.json', 'b.json'],
    ['distribution:verify', '--bogus'],
    ['distribution:verify', 'missing.json', '--json'],
    ['distribution:verify', '.'],
    ['distribution:desktop-report'],
    ['distribution:desktop-report', '--output'],
    ['distribution:desktop-report', '--bogus', 'x'],
    ['distribution:desktop-report', '--platform-code', '300'],
    ['distribution:desktop-report', '--output', 'r.json', '--output', 'r.json'],
    ['distribution:desktop-report', '--output', 'r.json'],
] as $argv) {
    $process = proc_open([$bin, ...$argv], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    echo '$ pam ', implode(' ', $argv), "\n", $out, $err, "[exit {$code}]\n\n";
}
