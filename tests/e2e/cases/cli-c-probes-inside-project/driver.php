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

// `pam extensions` and `pam doctor` run their PHP probes away from the
// project: `pam -r` preloads the project's autoloader, whose Composer
// platform check aborts when the project's extensions are not loaded.
$project = "{$case}/project";
mkdir("{$project}/vendor/composer", 0777, true);
mkdir("{$project}/.probe-bin", 0777, true);
$manifest = '{"require":{"php":">=8.4"}}';
file_put_contents("{$project}/composer.json", $manifest);
file_put_contents("{$project}/vendor/autoload.php", "<?php throw new RuntimeException('Composer detected issues in your platform');\n");
file_put_contents("{$project}/composer.lock", '{"content-hash":"' . md5($manifest) . '","packages":[],"packages-dev":[]}');

$extensions = pam(['extensions', '--json'], $project);
$report = json_decode($extensions['stdout'], true);
echo "extensions exit={$extensions['code']} ready=", json_encode($report['ready'] ?? null), "\n";
if ($extensions['code'] !== 0) {
    echo $extensions['stdout'], $extensions['stderr'];
}

// `pam doctor` compares Embed with the `php` on PATH, PAM's own launcher in a distribution.
symlink($bin, "{$project}/.probe-bin/php");
$doctor = pam(['doctor'], $project, ['PATH' => "{$project}/.probe-bin:" . getenv('PATH')]);
$output = $doctor['stdout'] . $doctor['stderr'];
echo 'doctor cli-inspection-failed=', json_encode(str_contains($output, 'PHP CLI inspection failed')),
    ' PAM-E005=', json_encode(str_contains($output, 'PAM-E005')), "\n";
remove_tree($project);
