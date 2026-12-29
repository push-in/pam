<?php

declare(strict_types=1);

// `pam composer` runs Composer with CLI identity (PAM_COMPOSER_MODE=1), and
// Composer passes its environment to every script. `@php` reruns
// PHP_BINARY, this pam, as `pam -d allow_url_fopen=… -d disable_functions=…
// -d memory_limit=… <args>` (Composer's EventDispatcher::getPhpExecCommand),
// so those processes keep the CLI identity, as under the PHP CLI. A server
// that a script starts with `pam start` serves HTTP: its workers report the
// pam SAPI (#1481) and do not pass the marker on (push-in/pam-team#974). The fake
// Composer below does what Composer does for each kind of script.
$bin = is_link('/proc/self/exe') ? readlink('/proc/self/exe') : PHP_BINARY; // PHP_BINARY: macOS has no /proc
$case = getcwd();

function write(string $path, string $contents): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $contents);
}

$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);

$app = "{$case}/app";
write("{$app}/composer.json", json_encode(['scripts' => ['dev' => 'pam start --workers 1']]) . "\n");
write("{$app}/index.php", <<<'PHP'
<?php
use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

Server::create(static fn (Request $request, Response $response): Response => $response->json([
    'sapi' => PHP_SAPI,
    'marker' => getenv('PAM_COMPOSER_MODE') ?: '-',
    'child' => trim((string) shell_exec('printenv PAM_COMPOSER_MODE')) ?: '-',
]))->listen((int) getenv('PAM_PORT'), '127.0.0.1');
PHP);
write("{$app}/sapi.php", "<?php echo 'sapi=', PHP_SAPI, ' marker=', getenv('PAM_COMPOSER_MODE') ?: '-', \"\\n\";\n");
write("{$case}/fake-composer.php", <<<'PHP'
<?php
// Composer itself, then the three kinds of script, with Composer's environment.
echo 'composer: sapi=', PHP_SAPI, "\n";
$php = [PHP_BINARY, '-d', 'allow_url_fopen=1', '-d', 'disable_functions=', '-d', 'memory_limit=-1'];
$run = static function (string $title, array $argv): void {
    $process = proc_open($argv, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    echo $title, ': ', trim($out), ' [exit ', proc_close($process), "]\n";
};
$run('@php -r', [...$php, '-r', 'echo "sapi=", PHP_SAPI, " marker=", getenv("PAM_COMPOSER_MODE") ?: "-";']);
$run('@php sapi.php', [...$php, 'sapi.php']);
$run('pam sapi.php', [PHP_BINARY, 'sapi.php']);

// `pam start --workers 1`, the dev script
$server = proc_open([PHP_BINARY, 'start', '--workers', '1'], [['file', '/dev/null', 'r'], ['file', 'server.log', 'w'], ['file', 'server.log', 'a']], $pipes);
$body = false;
for ($try = 0; $try < 200 && $body === false; $try++) {
    usleep(50000);
    $body = @file_get_contents('http://127.0.0.1:' . getenv('PAM_PORT') . '/');
}
echo 'pam start: ', $body === false ? 'no answer: ' . file_get_contents('server.log') : $body, "\n";
proc_terminate($server, 15);
echo 'pam start exit: ', proc_close($server), "\n";
PHP);

$environment = getenv();
$environment['PAM_COMPOSER'] = "{$case}/fake-composer.php";
$environment['PAM_PORT'] = (string) $port;
unset($environment['PAM_COMPOSER_MODE']);
$process = proc_open([$bin, 'composer', 'run-script', 'dev'], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $app, $environment);
$out = stream_get_contents($pipes[1]);
$err = stream_get_contents($pipes[2]);
$code = proc_close($process);
echo '$ pam composer run-script dev', "\n", $out, "[exit {$code}]\n";
if ($err !== '') {
    echo "[stderr]\n", $err;
}
