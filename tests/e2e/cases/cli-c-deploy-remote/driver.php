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

// `pam deploy:remote`: --dry-run prints the ssh/rsync steps; a real run goes
// through fake ssh/rsync executables on PATH (no host is ever contacted).
$shop = "{$case}/shop";
$release = static fn (string $text): string => preg_replace('/\b20\d{12}\b/', '<RELEASE>', $text);
$run = static function (array $argv, array $env = []) use ($shop, $release): void {
    $result = pam($argv, $shop, $env);
    $result['stdout'] = $release($result['stdout']);
    $result['stderr'] = $release($result['stderr']);
    show($argv, $result);
};
$run(['deploy:remote', '--dry-run']);
$run(['deploy:remote', '--dry-run', '--init', 'ops@other.example.test', '--path', '/srv/shop', '--name', 'shop-eu', '--pam', 'bin/pam', '--keep', '7']);
$log = "{$case}/fake.log";
$path = "{$shop}/fake:" . getenv('PATH');
$run(['deploy:remote', '--init'], ['PATH' => $path, 'FAKE_LOG' => $log]);
// The server generates APP_KEY: no command line on either side carries it.
$recorded = file_get_contents($log);
echo 'APP_KEY value in a command line: ', preg_match('/APP_KEY=base64:[A-Za-z0-9+\/]{43}=/', $recorded) === 1 ? 'yes' : 'no', "\n";
echo $release(preg_replace('/APP_KEY=base64:[A-Za-z0-9+\/=]{44}/', 'APP_KEY=base64:<KEY>', $recorded)), "\n";
unlink($log);
$run(['deploy:remote', 'deploy@app.example.test'], ['PATH' => $path, 'FAKE_LOG' => $log, 'FAKE_FAIL' => '1']);
echo $release(file_get_contents($log)), "\n";
// A PATH without ssh/rsync (only what a shell launcher needs).
mkdir("{$case}/tools");
foreach (['readlink', 'dirname'] as $tool) {
    symlink(trim((string) shell_exec('command -v ' . $tool)), "{$case}/tools/{$tool}");
}
$run(['deploy:remote', '--dry-run'], ['PATH' => "{$case}/tools"]);
$run(['deploy:remote'], ['PATH' => "{$case}/tools"]);
