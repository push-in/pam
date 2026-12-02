<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Manager\Daemon;
use Pam\Cli\Ops\Manager\LiveDashboard;
use Pam\Cli\Ops\Manager\LocalCommand;
use Pam\Cli\Ops\Manager\Paths;
use Pam\Cli\Ops\Term;

/**
 * `pam dashboard:stop [--json]`: SIGTERM to the PID of the dashboard state
 * file, only after its process start ticks match (never by name).
 */
final class DashboardStop implements Command, LocalCommand
{
    public static function names(): array
    {
        return ['dashboard:stop'];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::dispatch('dashboard:stop', $args, $io, $this);
    }

    public function local(array $args, Io $io): int
    {
        $json = Monit::parseJsonOnly($args, 'dashboard:stop');
        $paths = Paths::load();
        $statePath = $paths->liveDashboardState();
        $state = LiveDashboard::readState($statePath);
        if (LiveDashboard::running($state)) {
            if (!posix_kill($state['pid'], SIGTERM)) {
                $errno = posix_get_last_error();
                throw new \RuntimeException('cannot stop live manager dashboard: ' . posix_strerror($errno) . " (os error {$errno})");
            }
            $deadline = microtime(true) + 5;
            while (LiveDashboard::running($state) && microtime(true) < $deadline) {
                usleep(25000);
            }
            if (LiveDashboard::running($state)) {
                throw new \RuntimeException('live manager dashboard did not stop before the deadline');
            }
        }
        foreach ([$statePath, $paths->liveDashboardConfig()] as $path) {
            if (file_exists($path) && !@unlink($path)) {
                throw new \RuntimeException('cannot remove live dashboard state: ' . LiveDashboard::osError());
            }
        }
        $ui = Term::stdout($io);
        $ui->line($json ? LiveDashboard::stoppedJson() : 'Stopped live PAM manager dashboard');
        return 0;
    }
}
