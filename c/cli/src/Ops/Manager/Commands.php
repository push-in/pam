<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

use Pam\Cli\Command;

/** Process-manager command names (src/process_manager.rs run_local / daemon_managed_command). */
final class Commands
{
    /** Command name => class whose local() runs it (`pam __manager_local <command> ...`). */
    public const LOCAL = [
        'up' => Command\Up::class,
        'ps' => Command\Ps::class,
        'status' => Command\Status::class,
        'describe' => Command\Describe::class,
        'reload' => Command\Reload::class,
        'restart' => Command\Restart::class,
        'scale' => Command\Scale::class,
        'stop' => Command\Stop::class,
        'delete' => Command\Delete::class,
        'logs' => Command\Logs::class,
        'save' => Command\Save::class,
        'resurrect' => Command\Resurrect::class,
        'startup' => Command\Startup::class,
        'monit' => Command\Monit::class,
        'monit:history' => Command\MonitHistory::class,
        'dashboard' => Command\Dashboard::class,
        'dashboard:start' => Command\DashboardStart::class,
        'dashboard:status' => Command\DashboardStatus::class,
        'dashboard:stop' => Command\DashboardStop::class,
        'apply' => Command\Apply::class,
        'plan' => Command\Plan::class,
        'config:check' => Command\ConfigCheck::class,
        'deploy' => Command\Deploy::class,
        'deploy:history' => Command\DeployHistory::class,
        'rollback' => Command\Rollback::class,
        'traffic:start' => Command\TrafficStart::class,
        'traffic:set' => Command\TrafficSet::class,
        'traffic:promote' => Command\TrafficPromote::class,
        'traffic:abort' => Command\TrafficAbort::class,
        'traffic:status' => Command\TrafficStatus::class,
        'traffic:evaluate' => Command\TrafficEvaluate::class,
        'traffic:stop' => Command\TrafficStop::class,
        'daemon' => Command\Daemon::class,
        '__pamd' => Command\Pamd::class,
    ];

    /** daemon_managed_command(): run through pamd unless interactive. */
    public const DAEMON_MANAGED = [
        'up', 'ps', 'status', 'describe', 'reload', 'restart', 'scale', 'stop', 'delete', 'save', 'resurrect',
        'monit', 'monit:history', 'dashboard', 'dashboard:start', 'dashboard:status', 'dashboard:stop',
        'deploy', 'deploy:history', 'rollback', 'traffic:start', 'traffic:set', 'traffic:promote',
        'traffic:abort', 'traffic:status', 'traffic:evaluate', 'traffic:stop',
    ];

    public static function daemonManaged(string $command): bool
    {
        return in_array($command, self::DAEMON_MANAGED, true);
    }
}
