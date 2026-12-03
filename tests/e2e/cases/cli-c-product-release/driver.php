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

// PAM Product: `pam package` indexes the three surfaces' distributables in
// dist/product-release.json (+ .sha256); `pam release:verify` re-checks them.
$root = "{$case}/product";
step(['package'], $root);
foreach (['server' => ['shop-1.4.0-linux-x86_64.tar.gz', 'shop-1.4.0-linux-x86_64.tar.gz.sha256'],
          'native' => ['shop-1.4.0.aab', '.hidden'], 'desktop' => ['Shop-1.4.0.AppImage', 'shop_1.4.0_amd64.deb']] as $surface => $files) {
    @mkdir("{$root}/apps/{$surface}/dist", 0777, true);
    foreach ($files as $file) {
        file_put_contents("{$root}/apps/{$surface}/dist/{$file}", "{$surface} artifact {$file}\n");
    }
}
$result = step(['package'], $root);
echo file_get_contents("{$root}/dist/product-release.json"), file_get_contents("{$root}/dist/product-release.json.sha256"), "\n";
step(['package'], $root);
step(['release:verify'], $root);
step(['release:verify', 'dist/product-release.json'], "{$root}/apps");
step(['release:verify', 'a', 'b'], $root);
file_put_contents("{$root}/apps/native/dist/shop-1.4.0.aab", "tampered\n");
step(['release:verify'], $root);
file_put_contents("{$root}/dist/product-release.json", "{}\n", FILE_APPEND);
step(['release:verify'], $root);
step(['package', '--bogus'], $root);
mkdir("{$root}/elsewhere");
symlink("{$root}/apps/server/dist/shop-1.4.0-linux-x86_64.tar.gz", "{$root}/apps/desktop/dist/link.tar.gz");
step(['package', '--output', 'elsewhere'], $root);
unlink("{$root}/apps/desktop/dist/link.tar.gz");
file_put_contents("{$root}/apps/desktop/dist/bad name.zip", "x");
step(['package', '--output', 'elsewhere'], $root);
