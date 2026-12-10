<?php

declare(strict_types=1);

// Multi-step e2e driver: runs the binary under test (the Rust reference when
// recording, the candidate otherwise) and prints normalized results.
$bin = is_link('/proc/self/exe') ? readlink('/proc/self/exe') : PHP_BINARY; // PHP_BINARY: macOS has no /proc
$case = getcwd();

/** @return array{code: int, stdout: string, stderr: string} */
function pam(array $argv, ?string $cwd = null, array $env = []): array
{
    global $bin, $case;
    $out = tempnam(sys_get_temp_dir(), 'pam-e2e-out');
    $err = tempnam(sys_get_temp_dir(), 'pam-e2e-err');
    $environment = getenv();
    // The host's PHP configuration as the launcher saw it: none, unless a step says so.
    $env += ['PHPRC' => null, 'PHP_INI_SCAN_DIR' => null, 'PAM_HOST_PHP_SAVED' => null, 'PAM_HOST_PHPRC' => null, 'PAM_HOST_PHP_INI_SCAN_DIR' => null];
    foreach ($env as $name => $value) {
        if ($value === null) {
            unset($environment[$name]);
        } else {
            $environment[$name] = $value;
        }
    }
    // proc_open() drops a variable whose value is empty: env(1) sets those.
    $empty = array_keys(array_filter($environment, static fn ($value): bool => $value === ''));
    $command = $empty === [] ? [$bin, ...$argv] : ['/usr/bin/env', ...array_map(static fn (string $name): string => "{$name}=", $empty), $bin, ...$argv];
    $process = proc_open($command, [['file', '/dev/null', 'r'], ['file', $out, 'w'], ['file', $err, 'w']], $pipes, $cwd ?? $case, $environment);
    $code = proc_close($process);
    $result = ['code' => $code, 'stdout' => file_get_contents($out), 'stderr' => file_get_contents($err)];
    unlink($out);
    unlink($err);
    return $result;
}

function show(array $argv, array $result, bool $stderr = true): void
{
    echo '$ pam ', implode(' ', $argv), "\n";
    echo "[exit {$result['code']}]\n";
    if ($result['stdout'] !== '') {
        echo $result['stdout'], str_ends_with($result['stdout'], "\n") ? '' : "\n";
    }
    if ($stderr && $result['stderr'] !== '') {
        echo "[stderr]\n", $result['stderr'], str_ends_with($result['stderr'], "\n") ? '' : "\n";
    }
    echo "\n";
}

function step(array $argv, ?string $cwd = null, array $env = [], bool $stderr = true): array
{
    $result = pam($argv, $cwd, $env);
    show($argv, $result, $stderr);
    return $result;
}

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

// Commands that packages provide (pam-native, pam-desktop, pam-octane) are
// delegated to the project's registered command with its arguments and env.
$app = "{$case}/app";
foreach ([
    ['sign', '--platform', 'android'], ['mobile', 'run', '--device', 'emulator'], ['mobile', 'fail'], ['desktop', 'dev', '.'],
    ['octane:start', '--workers=2'], ['octane:stop'], ['octane:status'], ['octane:reload'],
    ['production', 'certify', '--fast'], ['production', 'certify', 'fail'],
] as $argv) {
    step($argv, $app);
}
step(['sign'], "{$app}/src");
step(['production', 'nope'], $app);

// A `bin` command gets the host's PHP configuration back (#527): what the
// launcher saved (PAM_HOST_*), or nothing, never PAM's own nor an empty
// PHP_INI_SCAN_DIR (which turns a system php's conf.d off). A `script` command
// runs PAM's PHP and keeps PAM's configuration.
$launched = ['PHPRC' => '/pam/etc/php.ini', 'PHP_INI_SCAN_DIR' => '/pam/etc/conf.d', 'PAM_HOST_PHP_SAVED' => '1'];
step(['sign'], $app, $launched);
step(['sign'], $app, $launched + ['PAM_HOST_PHPRC' => '/host/php.ini', 'PAM_HOST_PHP_INI_SCAN_DIR' => '/host/conf.d']);
step(['sign'], $app, $launched + ['PAM_HOST_PHP_INI_SCAN_DIR' => '']);
step(['desktop', 'dev', '.'], $app, $launched + ['PAM_HOST_PHP_INI_SCAN_DIR' => '/host/conf.d']);
