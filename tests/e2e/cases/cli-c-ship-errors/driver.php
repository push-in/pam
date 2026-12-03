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
    foreach ($env as $name => $value) {
        if ($value === null) {
            unset($environment[$name]);
        } else {
            $environment[$name] = $value;
        }
    }
    $process = proc_open([$bin, ...$argv], [['file', '/dev/null', 'r'], ['file', $out, 'w'], ['file', $err, 'w']], $pipes, $cwd ?? $case, $environment);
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

// Argument and context errors of the ship commands, outside any project.
$plain = "{$case}/plain";
foreach ([
    ['build', '--nope'], ['build', 'a', 'b'], ['build', '--output'], ['build', '--entry'], ['build', 'missing-dir'],
    ['build', '.'], ['build', '.', '--entry', '../x.php'], ['build', '.', '--entry', '/x.php'],
    ['package'], ['package', '--nope'], ['release', '--x'], ['release', '--check', 'extra'], ['release'], ['release', '--check'],
    ['release:verify'], ['production'], ['production', 'nope'], ['production', 'certify'],
    ['sign'], ['desktop', 'dev'], ['mobile', '--help'], ['octane:start', '--workers=2'], ['octane:stop'], ['octane:status'], ['octane:reload'],
    ['deploy:remote'], ['deploy:remote', '-oProxyCommand=x'], ['deploy:remote', 'host', '--bogus'], ['deploy:remote', 'host', 'other'],
    ['deploy:remote', 'bad host!'], ['deploy:remote', 'host', '--keep', '0'], ['deploy:remote', 'host', '--keep', 'x'],
    ['deploy:remote', 'host', '--workers', '0'], ['deploy:remote', 'host', '--workers', '70000'], ['deploy:remote', 'host', '--path', '../etc'],
    ['deploy:remote', 'host', '--path', 'a b'], ['deploy:remote', 'host', '--name', 'a;b'], ['deploy:remote', 'host', '--pam'],
    ['deploy:remote', 'host', '--health-check-url', 'https://example.test/'], ['deploy:remote', 'ops@example.test'],
    ['views:check'], ['views:check', 'src'],
] as $argv) {
    step($argv, $plain);
}
