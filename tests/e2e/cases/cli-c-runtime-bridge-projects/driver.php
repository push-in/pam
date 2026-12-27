<?php

declare(strict_types=1);

// A project that requires a bridge serving another framework's application
// from PAM workers (pushinbr/pam-leaf, pam-codeigniter, pam-symfony-runtime)
// is a PAM Runtime project without pam.json (#1265): its package commands
// run, and `pam doctor --fix` writes the pam.json. A project that only
// requires the framework is still not one.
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

function write(string $path, string $content): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }
    file_put_contents($path, $content);
}

/** A project requiring $packages; a pam-leaf among them is installed with its leaf:start command. */
function project(string $directory, array $packages): string
{
    global $case;
    $root = "{$case}/{$directory}";
    write("{$root}/composer.json", json_encode(['require' => array_fill_keys($packages, '*')], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $installed = [];
    if (in_array('pushinbr/pam-leaf', $packages, true)) {
        $installed[] = ['name' => 'pushinbr/pam-leaf', 'install-path' => '../pushinbr/pam-leaf', 'extra' => ['pam' => ['commands' => [
            'leaf:start' => ['script' => 'bin/pam-leaf', 'arguments' => ['start'], 'description' => 'Serve the Leaf application from PAM workers'],
        ]]]];
        write("{$root}/vendor/pushinbr/pam-leaf/bin/pam-leaf", "<?php\necho 'pam-leaf: ', implode(' ', array_slice(\$argv, 1)), \"\\n\";\n");
    }
    write("{$root}/vendor/autoload.php", "<?php\n"); // installed: `doctor --fix` does not run Composer
    write("{$root}/vendor/composer/installed.json", json_encode(['packages' => $installed], JSON_UNESCAPED_SLASHES) . "\n");
    return $root;
}

/** `pam doctor --fix`: the line about pam.json and the file it wrote (the audit that follows depends on the host). */
function fix(string $root): void
{
    $result = pam(['doctor', '--fix'], $root);
    echo '$ pam doctor --fix', "\n";
    foreach (explode("\n", $result['stdout'] . $result['stderr']) as $line) {
        if (str_contains($line, 'pam.json') || str_contains($line, 'PAM-E')) {
            echo $line, "\n";
        }
    }
    echo is_file("{$root}/pam.json") ? file_get_contents("{$root}/pam.json") : "[no pam.json]\n", "\n";
}

$leaf = project('leaf-app', ['leafs/leaf', 'pushinbr/pam-leaf']);
step(['leaf:start', '--workers', '2', '--port', '8000'], $leaf);
step(['leaf:start'], "{$leaf}/vendor");
fix($leaf);
step(['leaf:start', '--workers', '2'], $leaf);

foreach (['codeigniter-app' => ['codeigniter4/framework', 'pushinbr/pam-codeigniter'], 'symfony-app' => ['symfony/framework-bundle', 'pushinbr/pam-symfony-runtime']] as $directory => $packages) {
    $root = project($directory, $packages);
    step(['clean', '--dry-run'], $root);
    fix($root);
}

// The framework alone, with pam-leaf's command installed: not a PAM project.
$plain = project('plain-leaf-app', ['leafs/leaf']);
write("{$plain}/vendor/composer/installed.json", file_get_contents("{$leaf}/vendor/composer/installed.json"));
write("{$plain}/vendor/pushinbr/pam-leaf/bin/pam-leaf", file_get_contents("{$leaf}/vendor/pushinbr/pam-leaf/bin/pam-leaf"));
step(['leaf:start'], $plain);
step(['clean', '--dry-run'], $plain);
fix($plain);
