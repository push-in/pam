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

// `pam build` bundles the PHP configuration PAM runs with (PHPRC,
// PHP_INI_SCAN_DIR, PAM_EXTENSION_DIR) and bin/pam-run pins it, so the
// bundle ignores the configuration of the host it runs on.
$project = "{$case}/project";
$runtime = "{$case}/runtime";
$bundle = "{$case}/bundle";
mkdir("{$project}/app", 0777, true);
file_put_contents("{$project}/index.php", "<?php echo ini_get('memory_limit'), '|', ini_get('precision'), '|', basename((string) getenv('PAM_EXTENSION_DIR')), PHP_EOL;\n");
mkdir("{$runtime}/conf.d", 0777, true);
mkdir("{$runtime}/extensions", 0777, true);
file_put_contents("{$runtime}/php.ini", "memory_limit=77M\n");
file_put_contents("{$runtime}/conf.d/20-precision.ini", "precision=11\n");
file_put_contents("{$runtime}/extensions/sample.so", 'not loaded');

$build = pam(['build', $project, '--output', $bundle], $case, [
    'PHPRC' => "{$runtime}/php.ini",
    'PHP_INI_SCAN_DIR' => "{$runtime}/conf.d",
    'PAM_EXTENSION_DIR' => "{$runtime}/extensions",
]);
echo "build exit={$build['code']}\n";
if ($build['code'] !== 0) {
    echo $build['stdout'], $build['stderr'];
}
foreach (['etc/php.ini', 'etc/conf.d/20-precision.ini', 'lib/php/extensions/sample.so'] as $file) {
    echo $file, ' ', is_file("{$bundle}/{$file}") ? 'bundled' : 'missing', "\n";
}
$manifest = json_decode((string) file_get_contents("{$bundle}/manifest.json"), true);
echo 'manifest ', json_encode([
    'phpIni' => $manifest['phpIni'] ?? null,
    'phpIniScanDirs' => $manifest['phpIniScanDirs'] ?? null,
    'phpExtensionDir' => $manifest['phpExtensionDir'] ?? null,
], JSON_UNESCAPED_SLASHES), "\n";

$out = tempnam(sys_get_temp_dir(), 'pam-e2e-run');
$environment = getenv();
$environment['PHPRC'] = '/nonexistent/php.ini';
$environment['PHP_INI_SCAN_DIR'] = '/nonexistent';
$environment['PAM_EXTENSION_DIR'] = '/nonexistent';
$process = proc_open(["{$bundle}/bin/pam-run"], [['file', '/dev/null', 'r'], ['file', $out, 'w'], ['file', '/dev/null', 'w']], $pipes, $case, $environment);
$code = proc_close($process);
echo "bundle exit={$code} output=", trim((string) file_get_contents($out)), "\n";
unlink($out);
remove_tree($bundle);
remove_tree($project);
remove_tree($runtime);
