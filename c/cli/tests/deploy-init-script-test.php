<?php

declare(strict_types=1);

// The script `pam deploy:remote --init` runs on the server, run here with bash
// in a scratch directory: it writes ROOT/shared/.env with a key the server
// generates (mode 0600, at the line of .env.example), and no command it
// starts gets the key as an argument. Every external command goes through a
// shim that records its arguments; systemctl and loginctl are stand-ins.
// Run with any PHP >= 8.2 CLI and bash: php c/cli/tests/deploy-init-script-test.php
require dirname(__DIR__) . '/src/autoload.php';

use Pam\Cli\Ship\RemoteDeploy;

$failures = 0;
$checks = 0;
$check = static function (bool $condition, string $label) use (&$failures, &$checks): void {
    $checks++;
    if (!$condition) {
        fwrite(STDERR, "FAIL {$label}\n");
        $failures++;
    }
};

$bash = trim((string) shell_exec('command -v bash'));
if ($bash === '') {
    fwrite(STDERR, "FAIL bash is required\n");
    exit(1);
}
$scratch = sys_get_temp_dir() . '/pam-deploy-init-' . bin2hex(random_bytes(4));
mkdir($scratch . '/shims', 0700, true);
mkdir($scratch . '/home', 0700);
$argvLog = $scratch . '/argv.log';
// One write per call, so the two sides of a pipe do not mix their lines.
$record = "line=\${0##*/}; for a in \"\$@\"; do line=\"\$line [\$a]\"; done; printf '%s\\n' \"\$line\" >> \"\$ARGV_LOG\"\n";
foreach (['mkdir', 'head', 'base64', 'rm', 'mv', 'cat', 'id'] as $command) {
    $real = trim((string) shell_exec('command -v ' . escapeshellarg($command)));
    file_put_contents("{$scratch}/shims/{$command}", "#!/bin/sh\n{$record}exec " . escapeshellarg($real) . " \"\$@\"\n");
    chmod("{$scratch}/shims/{$command}", 0755);
}
foreach (['systemctl', 'loginctl'] as $command) {
    file_put_contents("{$scratch}/shims/{$command}", "#!/bin/sh\n{$record}");
    chmod("{$scratch}/shims/{$command}", 0755);
}

/**
 * Builds the --init script the way `pam deploy:remote --init` does for an
 * application with this .env.example, and runs it.
 *
 * @return array{script: string, environment: string, code: int, output: string}
 */
$init = static function (string $root, string $example) use ($scratch, $bash, $argvLog): array {
    $app = "{$scratch}/app";
    if (!is_dir($app)) {
        mkdir($app);
    }
    file_put_contents("{$app}/.env.example", $example);
    $environment = new ReflectionMethod(RemoteDeploy::class, 'productionEnvironment');
    [$text, $forced] = $environment->invoke(null, $app);
    $deploy = RemoteDeploy::parse(['deploy@server.test', '--init', '--path', $root, '--name', 'shop'], null, 'shop');
    $script = RemoteDeploy::initScript($deploy, "[Unit]\nDescription=shop\n", $text, $forced);
    $process = proc_open(
        [$bash, '-c', $script],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]],
        $pipes,
        $scratch,
        ['PATH' => "{$scratch}/shims", 'HOME' => "{$scratch}/home", 'ARGV_LOG' => $argvLog],
    );
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return ['script' => $script, 'environment' => $text, 'code' => proc_close($process), 'output' => (string) $output];
};

$laravel = "APP_NAME=Shop\nAPP_ENV=local\nAPP_KEY=\nAPP_DEBUG=true\nDB_PASSWORD= spaced \\n kept \nLOG_LEVEL=debug\n";

// A Laravel application: the key is made on the server.
$root = "{$scratch}/srv/shop";
$first = $init($root, $laravel);
$check($first['code'] === 0, "the script exits 0, got {$first['code']}: {$first['output']}");
$check(!preg_match('/APP_KEY=base64:[A-Za-z0-9+\/]{43}=/', $first['script']), 'the script carries no key');
$file = "{$root}/shared/.env";
$written = is_file($file) ? (string) file_get_contents($file) : '';
$check(is_file($file) && (fileperms($file) & 0777) === 0600, sprintf('.env is 0600, got %o', is_file($file) ? fileperms($file) & 0777 : 0));
$check(!file_exists("{$file}.pam-new"), 'no temporary file is left');
$expected = explode("\n", $first['environment']);
$lines = explode("\n", $written);
$at = array_search('APP_KEY=<generated>', $expected, true);
$check($at === 2 && count($lines) === count($expected), 'APP_KEY stays at the line of .env.example');
$key = $lines[$at === false ? 0 : $at] ?? '';
$check(preg_match('#^APP_KEY=base64:([A-Za-z0-9+/]{43}=)$#D', $key, $match) === 1
    && strlen((string) base64_decode($match[1], true)) === 32, "APP_KEY is base64 of 32 bytes, got {$key}");
$expected[(int) $at] = $key;
$check($lines === $expected, "the other lines are the production .env, byte for byte:\n{$written}");
$log = (string) @file_get_contents($argvLog);
$check(str_contains($log, "head [-c] [32] [/dev/urandom]\n") && str_contains($log, "\nbase64\n") && str_contains($log, "\nmv [-f]"), "the shims saw the external commands:\n{$log}");
$check(isset($match[1]) && !str_contains($log, $match[1]), "no command got the key as an argument:\n{$log}");
$check(str_contains($first['output'], 'a new APP_KEY; review it'), "the server says it made a key: {$first['output']}");

// Run again: an existing .env is kept as it is.
$again = $init($root, $laravel);
$check($again['code'] === 0 && file_get_contents($file) === $written, 'a second --init keeps the .env');

// Each server gets its own key.
$other = $init("{$scratch}/srv/other", $laravel);
$otherKey = explode("\n", (string) @file_get_contents("{$scratch}/srv/other/shared/.env"))[2] ?? '';
$check($other['code'] === 0 && str_starts_with($otherKey, 'APP_KEY=base64:') && $otherKey !== $key, 'another server gets another key');

// Without APP_ variables nothing makes a key.
@unlink($argvLog);
$plain = $init("{$scratch}/srv/plain", "PAM_PORT=3000\n");
$check($plain['code'] === 0 && file_get_contents("{$scratch}/srv/plain/shared/.env") === "PAM_PORT=3000\nSESSION_SECURE_COOKIE=true\nPAM_ENV=production\n", 'a plain .env is written as before');
$check(!str_contains((string) @file_get_contents($argvLog), 'urandom'), 'no key is made without APP_ variables');

exec('rm -rf ' . escapeshellarg($scratch));
if ($failures > 0) {
    exit(1);
}
echo "deploy init script: {$checks} checks\n";
