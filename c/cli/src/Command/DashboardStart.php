<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\AdminAuth;
use Pam\Cli\Ops\Executable;
use Pam\Cli\Ops\Fs;
use Pam\Cli\Ops\Manager\Daemon;
use Pam\Cli\Ops\Manager\LiveDashboard;
use Pam\Cli\Ops\Manager\LocalCommand;
use Pam\Cli\Ops\Manager\Paths;
use Pam\Cli\Ops\Manager\Validate;
use Pam\Cli\Ops\Proc;
use Pam\Cli\Ops\Term;

/** `pam dashboard:start --token-file FILE [--listen IP:PORT] [--json]` (live_dashboard_start). */
final class DashboardStart implements Command, LocalCommand
{
    public static function names(): array
    {
        return ['dashboard:start'];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::dispatch('dashboard:start', $args, $io, $this);
    }

    public function local(array $args, Io $io): int
    {
        $listen = ['127.0.0.1', 9615, false];
        $tokenFile = null;
        $json = false;
        for ($index = 0; $index < count($args); $index++) {
            $argument = $args[$index];
            if ($argument === '--listen') {
                $listen = Validate::socketAddress(Validate::requiredUtf8($args[++$index] ?? null, '--listen'))
                    ?? throw new \RuntimeException('--listen requires IP:port');
            } elseif ($argument === '--token-file') {
                $tokenFile = Validate::requiredUtf8($args[++$index] ?? null, '--token-file');
            } elseif ($argument === '--json') {
                $json = true;
            } else {
                throw new \RuntimeException("unknown dashboard:start option: {$argument}");
            }
        }
        if (!Validate::isLoopback($listen[0]) || $listen[1] === 0) {
            throw new \RuntimeException('dashboard:start requires an explicit loopback IP and non-zero port');
        }
        if ($tokenFile === null) {
            throw new \RuntimeException('dashboard:start requires --token-file');
        }
        $resolved = $tokenFile === '' ? false : @realpath($tokenFile);
        if ($resolved === false) {
            $reason = $tokenFile === '' || !file_exists($tokenFile) ? 'No such file or directory (os error 2)' : 'Permission denied (os error 13)';
            throw new \RuntimeException("cannot resolve dashboard token file: {$reason}");
        }
        clearstatcache(true, $resolved);
        $stat = @stat($resolved);
        if ($stat === false) {
            throw new \RuntimeException('cannot inspect dashboard token file: ' . LiveDashboard::osError());
        }
        if (($stat['mode'] & 0077) !== 0) {
            throw new \RuntimeException('dashboard token file must be owner-only (mode 0600 or stricter)');
        }
        $token = AdminAuth::readFile($resolved);
        $paths = Paths::load();
        $statePath = $paths->liveDashboardState();
        $existing = LiveDashboard::tryReadState($statePath);
        if ($existing !== null && LiveDashboard::running($existing)) {
            throw new \RuntimeException('live manager dashboard is already online');
        }
        if (file_exists($statePath) && !@unlink($statePath)) {
            throw new \RuntimeException('cannot remove stale dashboard state: ' . LiveDashboard::osError());
        }
        $configPath = $paths->liveDashboardConfig();
        Fs::writePrivateJson($configPath, [
            'schemaVersion' => 1,
            'listen' => Validate::formatAddress($listen),
            'tokenSha256' => array_values(unpack('C*', hash('sha256', $token, true))),
        ]);
        $stdout = Fs::secureAppendPath("{$paths->logs}/live-dashboard.out.log");
        $stderr = Fs::secureAppendPath("{$paths->logs}/live-dashboard.error.log");
        try {
            $pid = Proc::spawn([...Executable::self(), '__manager_dashboard_server', $configPath, $statePath], null, null, [0 => '/dev/null', 1 => $stdout, 2 => $stderr], true);
        } catch (\RuntimeException $error) {
            throw new \RuntimeException("cannot start live manager dashboard: {$error->getMessage()}");
        }
        $deadline = microtime(true) + 5;
        while (true) {
            $state = LiveDashboard::tryReadState($statePath);
            if ($state !== null && LiveDashboard::running($state)) {
                break;
            }
            // The server is detached; reap it only if it already failed.
            Proc::wait($pid);
            if (microtime(true) >= $deadline) {
                throw new \RuntimeException('live manager dashboard did not become ready; inspect live-dashboard.error.log');
            }
            usleep(25000);
        }
        Term::stdout($io)->line(LiveDashboard::describe($state, $json));
        return 0;
    }
}
