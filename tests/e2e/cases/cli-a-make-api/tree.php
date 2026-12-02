<?php

declare(strict_types=1);

// Runs `pam <command>` groups separated by `::` (the first in this directory,
// the others inside ./app), then prints the tree of ./app with content hashes.
$groups = [[]];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '::') {
        $groups[] = [];
    } else {
        $groups[count($groups) - 1][] = $argument;
    }
}
$root = getcwd();
$undate = static fn (string $text): string => (string) preg_replace('/\d{8}\.\d{6}/', '<DATE>', $text);
foreach ($groups as $index => $command) {
    $process = proc_open(
        [PHP_BINARY, ...$command],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $index === 0 ? $root : $root . '/app',
    );
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    echo '$ pam ', implode(' ', $command), "\n", $undate($out), $undate($err), "exit {$code}\n";
}
$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root . '/app', FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST,
);
$lines = [];
foreach ($files as $path => $file) {
    $relative = substr($path, strlen($root) + 1);
    if ($file->isDir()) {
        $lines[] = $relative . '/';
        continue;
    }
    $hash = basename($relative) === '.env' || $undate($relative) !== $relative
        ? '<varies>'
        : md5_file($path);
    $lines[] = sprintf('%s %s %s', $undate($relative), $file->isExecutable() ? 'x' : '-', $hash);
}
sort($lines, SORT_STRING);
echo implode("\n", $lines), "\n";
