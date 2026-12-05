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

/** `pam dashboard:status [--json]`: exit 0 when the live dashboard is online, 1 otherwise. */
final class DashboardStatus implements Command, LocalCommand
{
    public static function names(): array
    {
        return ['dashboard:status'];
    }

    public function run(array $args, Io $io): int
    {
        return Daemon::dispatch('dashboard:status', $args, $io, $this);
    }

    public function local(array $args, Io $io): int
    {
        $json = Monit::parseJsonOnly($args, 'dashboard:status');
        $state = LiveDashboard::tryReadState(Paths::load()->liveDashboardState());
        $online = $state !== null && LiveDashboard::running($state);
        $ui = Term::stdout($io);
        if ($online) {
            $ui->line(LiveDashboard::describe($state, $json));
        } elseif ($json) {
            $ui->line(LiveDashboard::stoppedJson());
        } else {
            $ui->line('Live PAM manager dashboard is stopped');
        }
        return $online ? 0 : 1;
    }
}
