<?php

declare(strict_types=1);

// `pam build` of an app that formats a price and a date with intl, then the
// bundle run where the installation cannot help: a clean environment and the
// bundle's own share/pam. A static build keeps ICU's data in share/pam/icu,
// apart from the binary; a shared build loads it from lib/ (libicudata).
$bin = is_link('/proc/self/exe') ? readlink('/proc/self/exe') : PHP_BINARY;
$installRoot = dirname($bin, 2);
$case = getcwd();
$output = sys_get_temp_dir() . '/pam-e2e-build-intl-' . getmypid();

function remove_tree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            remove_tree("{$path}/{$entry}");
        }
    }
    rmdir($path);
}

remove_tree($output);
$build = proc_open([$bin, 'build', "{$case}/app", '--output', $output], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['pipe', 'w']], $pipes);
$stderr = stream_get_contents($pipes[2]);
echo 'build: exit ', proc_close($build), "\n", $stderr;

// The ICU data the installation keeps apart travels with the bundle.
$apart = is_dir("{$installRoot}/share/pam/icu") ? scandir("{$installRoot}/share/pam/icu") : [];
$missing = array_values(array_filter($apart, static fn (string $name): bool => $name[0] !== '.' && !is_file("{$output}/share/pam/icu/{$name}")));
echo 'ICU data of the installation in the bundle: ', $missing === [] ? 'yes' : 'missing ' . implode(', ', $missing), "\n";

$process = proc_open(["{$output}/bin/pam-run"], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, sys_get_temp_dir(), ['PATH' => '/usr/bin:/bin', 'HOME' => sys_get_temp_dir(), 'NO_COLOR' => '1']);
$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
echo 'launch (clean environment): exit ', proc_close($process), "\n", $stdout, str_replace($output, '<OUTPUT>', $stderr);
remove_tree($output);
