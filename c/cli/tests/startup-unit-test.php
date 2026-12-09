<?php

declare(strict_types=1);

// `pam startup --print/--install` writes a unit that runs the distribution's
// bin/pam-run launcher (it exports the PHP configuration) when it exists,
// through the installer's `pam` link when one points to it, so the unit
// follows `pam self-update`. After an update, `pam self-update` says when a
// running pamd or the unit still holds the previous release.
// Run with any PHP >= 8.2 CLI: php c/cli/tests/startup-unit-test.php
require dirname(__DIR__) . '/src/autoload.php';

use Pam\Cli\Ops\Manager\Manager;

$root = sys_get_temp_dir() . '/pam-startup-unit-test-' . getmypid();
$failures = 0;
$cases = 0;
$check = static function (string $label, bool $ok) use (&$failures, &$cases): void {
    $cases++;
    if (!$ok) {
        fwrite(STDERR, "FAIL {$label}\n");
        $failures++;
    }
};
mkdir("{$root}/bin", 0777, true);
mkdir("{$root}/libexec", 0777, true);
touch("{$root}/bin/pam");
touch("{$root}/libexec/pam-engine");
$check('no launcher: the binary itself', Manager::serviceLauncher("{$root}/bin/pam") === "{$root}/bin/pam");

file_put_contents("{$root}/bin/pam-run", "#!/bin/sh\n");
$launcher = Manager::serviceLauncher("{$root}/bin/pam");
$unit = Manager::systemdUnit($launcher);
$check('launcher next to bin/pam', $launcher === "{$root}/bin/pam-run");
$check('ExecStart runs the launcher', str_contains($unit, "ExecStart={$root}/bin/pam-run __pamd\n"));
$check('ExecStop runs the launcher', str_contains($unit, "ExecStop={$root}/bin/pam-run daemon stop\n"));
$check('engine in libexec/ finds bin/pam-run', Manager::serviceLauncher("{$root}/libexec/pam-engine") === "{$root}/bin/pam-run");

// The installer's link (install.sh: PAM_BIN_DIR, else XDG_BIN_HOME, else
// ~/.local/bin, then PATH) wins over the resolved launcher, so the unit
// starts whatever release `pam self-update` activated last.
$environment = [];
foreach (['HOME', 'PATH', 'PAM_BIN_DIR', 'XDG_BIN_HOME', 'PAM_MANAGER_STATE_DIR', 'PAM_MANAGER_RUNTIME_DIR'] as $name) {
    $environment[$name] = getenv($name);
}
$restore = static function () use ($environment): void {
    foreach ($environment as $name => $value) {
        putenv($value === false ? $name : "{$name}={$value}");
    }
};
mkdir("{$root}/links", 0777, true);
mkdir("{$root}/home/.local/bin", 0777, true);
mkdir("{$root}/other/bin", 0777, true);
file_put_contents("{$root}/other/bin/pam-run", "#!/bin/sh\n");
putenv("HOME={$root}/home");
putenv('PATH=relative:/usr/bin:/bin');
putenv('PAM_BIN_DIR');
putenv('XDG_BIN_HOME');
$check('no link: the launcher', Manager::installedLink("{$root}/bin/pam-run") === null);
symlink("{$root}/other/bin/pam-run", "{$root}/home/.local/bin/pam");
$check('a link to another release is not this one', Manager::installedLink("{$root}/bin/pam-run") === null);
unlink("{$root}/home/.local/bin/pam");
symlink("{$root}/bin/pam-run", "{$root}/home/.local/bin/pam");
$check('~/.local/bin/pam by default', Manager::installedLink("{$root}/bin/pam-run") === "{$root}/home/.local/bin/pam");
symlink("{$root}/bin/pam-run", "{$root}/links/pam");
putenv("PAM_BIN_DIR={$root}/links");
$link = Manager::installedLink("{$root}/bin/pam-run");
$check('PAM_BIN_DIR first, as install.sh', $link === "{$root}/links/pam");
$unit = Manager::systemdUnit((string) $link);
$check('ExecStart runs the link', str_contains($unit, "ExecStart={$root}/links/pam __pamd\n"));
$check('ExecStop runs the link', str_contains($unit, "ExecStop={$root}/links/pam daemon stop\n"));
putenv('PAM_BIN_DIR');
unlink("{$root}/home/.local/bin/pam");
copy("{$root}/bin/pam-run", "{$root}/home/.local/bin/pam");
putenv("PATH=relative:{$root}/links:/usr/bin");
$check('a regular file named pam is not the link; PATH finds it', Manager::installedLink("{$root}/bin/pam-run") === "{$root}/links/pam");
unlink("{$root}/home/.local/bin/pam");

// unitCommand() undoes systemdUnit()'s escaping.
mkdir("{$root}/home/.config/systemd/user", 0777, true);
$unitPath = "{$root}/home/.config/systemd/user/pamd.service";
file_put_contents($unitPath, Manager::systemdUnit("{$root}/my 100% pam/bin/pam-run"));
$check('unitCommand reads the escaped ExecStart', Manager::unitCommand($unitPath) === "{$root}/my 100% pam/bin/pam-run");

// updateNotice(): no pamd (an empty runtime directory) and a unit that runs
// the link say nothing; a unit pinned to a release path asks for
// `pam startup --install`.
putenv("PAM_MANAGER_STATE_DIR={$root}/state");
putenv("PAM_MANAGER_RUNTIME_DIR={$root}/run");
putenv("PAM_BIN_DIR={$root}/links");
file_put_contents($unitPath, Manager::systemdUnit("{$root}/links/pam"));
$check('unit on the link, no pamd: nothing to say', Manager::updateNotice() === []);
file_put_contents($unitPath, Manager::systemdUnit("{$root}/other/bin/pam-run"));
$notice = implode("\n", Manager::updateNotice());
$check('pinned unit: pam startup --install', str_contains($notice, "runs {$root}/other/bin/pam-run") && str_contains($notice, 'pam startup --install'));
$check('pinned unit, no pamd: no daemon step', !str_contains($notice, 'pam daemon stop'));
file_put_contents($unitPath, Manager::systemdUnit("{$root}/links/pam"));

// A pamd answering the ping (a child that serves one request on the socket,
// with its own PID, and lives until its stdin closes, as a real pamd outlives
// the ping): on Linux its /proc/<pid>/exe tells whether it already runs the
// release the link activates.
$pamd = static function () use ($root): array {
    $socket = "{$root}/run/pamd.sock";
    @unlink($socket);
    $code = '$s = stream_socket_server("unix://" . getenv("PAM_TEST_PAMD_SOCKET"), $e, $m); echo "ready\n"; '
        . '$c = stream_socket_accept($s, 10); stream_get_contents($c); '
        . 'fwrite($c, json_encode(["schemaVersion" => 1, "ok" => true, "pid" => getmypid(), "message" => "ok"]) . "\n"); '
        . 'fclose($c); stream_get_contents(STDIN);';
    $environment = getenv();
    $environment['PAM_TEST_PAMD_SOCKET'] = $socket;
    $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
    $ready = is_resource($process) ? fgets($pipes[1]) : false;
    return [$process, $pipes, $ready === "ready\n", proc_get_status($process)['pid']];
};
$stop = static function ($process, array $pipes): void {
    fclose($pipes[0]);
    proc_close($process);
};
if (PHP_OS_FAMILY === 'Linux') {
    @mkdir("{$root}/run", 0700, true);
    [$process, $pipes, $ready, $pid] = $pamd();
    $notice = implode("\n", Manager::updateNotice());
    $stop($process, $pipes);
    $check('pamd of another release: the two steps', $ready && str_contains($notice, "pamd (PID {$pid})")
        && str_contains($notice, 'pam daemon stop') && str_contains($notice, 'pam restart <app>'));
    // The link now activates the release whose binary the pamd runs.
    unlink("{$root}/links/pam");
    symlink((string) realpath(PHP_BINARY), "{$root}/links/pam");
    [$process, $pipes, $ready, $pid] = $pamd();
    $notice = Manager::updateNotice();
    $stop($process, $pipes);
    $check('pamd of the activated release: nothing to say', $ready && $notice === []);
}
$restore();

$remove = static function (string $path) use (&$remove): void {
    if (is_link($path) || !is_dir($path)) {
        unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            $remove("{$path}/{$entry}");
        }
    }
    rmdir($path);
};
$remove($root);
if ($failures > 0) {
    exit(1);
}
echo "startup unit and update notice: {$cases} cases\n";
