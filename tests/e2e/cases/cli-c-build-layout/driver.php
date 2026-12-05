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

// `pam build` of a sample app into a temporary directory: the app tree, the
// bundle entries both runtimes share, the manifest and the launcher.
$app = "{$case}/app";
// .env, .git, .pam and node_modules never ship; created here (git cannot keep them).
rename("{$app}/dotenv", "{$app}/.env");
mkdir("{$app}/.git");
file_put_contents("{$app}/.git/HEAD", "ref: refs/heads/main\n");
mkdir("{$app}/node_modules/left-pad", 0777, true);
file_put_contents("{$app}/node_modules/left-pad/index.js", "module.exports = 1;\n");
symlink('src/greeting.php', "{$app}/linked.php");

$output = sys_get_temp_dir() . '/pam-e2e-build-' . getmypid();
remove_tree($output);
$result = pam(['build', $app, '--output', $output, '--entry', 'public/index.php']);
echo "[exit {$result['code']}]\n", str_replace($output, '<OUTPUT>', $result['stdout']), $result['stderr'];

$files = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$output}/app", FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($iterator as $path => $info) {
    $files[] = substr($path, strlen($output) + 1) . ($info->isDir() ? '/' : '');
}
sort($files);
echo "\napp tree:\n  ", implode("\n  ", $files), "\n";
echo "\nbin: ", implode(' ', array_values(array_diff(scandir("{$output}/bin"), ['.', '..']))), "\n";
echo 'bin/pam executable: ', is_executable("{$output}/bin/pam") ? 'yes' : 'no', "\n";
echo 'bin/pam-run executable: ', is_executable("{$output}/bin/pam-run") ? 'yes' : 'no', "\n";
// libphp ships as lib/libphp.so next to a shared pam; a static pam embeds it
// (manifest phpLibrary "embedded", as Rust's static builds; tests/cli.rs
// accepts both).
$phpLibrary = json_decode(file_get_contents("{$output}/manifest.json"), true)['phpLibrary'] ?? null;
$phpLibraryShipped = $phpLibrary === 'embedded'
    ? !is_file("{$output}/lib/libphp.so")
    : $phpLibrary === 'lib/libphp.so' && is_file("{$output}/lib/libphp.so");
echo 'PHP library: ', $phpLibraryShipped ? 'shipped' : 'missing', "\n";
echo "\nlauncher:\n", file_get_contents("{$output}/bin/pam-run");

$manifest = json_decode(file_get_contents("{$output}/manifest.json"), true);
echo "\nmanifest:\n";
echo '  keys: ', implode(', ', array_keys($manifest)), "\n";
echo '  pamVersion: ', preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/', $manifest['pamVersion']) ? '<VERSION>' : $manifest['pamVersion'], "\n";
// The target is the build host's <arch>-<os> (x86_64 or aarch64): checked against
// the machine, printed normalized so the case runs on every architecture.
$machine = php_uname('m') === 'arm64' ? 'aarch64' : php_uname('m');
$os = PHP_OS_FAMILY === 'Darwin' ? 'macos' : strtolower(PHP_OS_FAMILY);
$target = $manifest['target'] === "{$machine}-{$os}" ? "<ARCH>-{$os}" : $manifest['target'];
echo "  target: {$target}\n  entry: {$manifest['entry']}\n  phpLibrary: " . ($phpLibraryShipped ? '<PHP_LIBRARY>' : $manifest['phpLibrary']) . "\n";
$paths = array_column($manifest['files'], 'path');
$sorted = $paths;
sort($sorted, SORT_STRING);
echo '  files sorted: ', $paths === $sorted ? 'yes' : 'no', "\n";
echo '  manifest.json listed: ', in_array('manifest.json', $paths, true) ? 'yes' : 'no', "\n";
$verified = true;
foreach ($manifest['files'] as $file) {
    $path = "{$output}/{$file['path']}";
    $verified = $verified && filesize($path) === $file['bytes'] && hash_file('sha256', $path) === $file['sha256'];
    if (str_starts_with($file['path'], 'app/') || str_starts_with($file['path'], 'bin/')) {
        $hash = str_starts_with($file['path'], 'bin/pam') && $file['path'] === 'bin/pam' ? '<BINARY>' : $file['sha256'];
        echo "  {$file['path']} {$hash}\n";
    }
}
echo '  every listed file matches: ', $verified ? 'yes' : 'no', "\n";
echo '  bin/pam matches the running binary: ',
    hash_file('sha256', "{$output}/bin/pam") === hash_file('sha256', $bin) ? 'yes' : 'no', "\n";
echo "  manifest ends with newline: ", str_ends_with(file_get_contents("{$output}/manifest.json"), "\n") ? 'yes' : 'no', "\n";

$launch = [];
$process = proc_open(["{$output}/bin/pam-run", 'a', 'b'], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, sys_get_temp_dir(), ['PATH' => '/usr/bin:/bin', 'HOME' => getenv('HOME'), 'NO_COLOR' => '1']);
$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
echo "\nlaunch (clean environment): exit ", proc_close($process), "\n", str_replace($output, "<OUTPUT>", $stdout . $stderr);

$again = pam(['build', $app, '--output', $output]);
echo "\nrebuild into the same output: exit {$again['code']}\n", str_replace($output, '<OUTPUT>', $again['stderr']);
remove_tree($output);
