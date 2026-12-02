<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ops\Manager\Daemon;
use Pam\Cli\Ops\Manager\LiveDashboard;

/** Hidden `pam __manager_dashboard_server CONFIG STATE`: the detached live dashboard server. */
final class ManagerDashboardServer implements Command
{
    public static function names(): array
    {
        return ['__manager_dashboard_server'];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::guard(static function () use ($args): int {
            if (count($args) !== 2) {
                throw new \RuntimeException('__manager_dashboard_server requires config and state paths');
            }
            return LiveDashboard::serve($args[0], $args[1]);
        });
    }
}
