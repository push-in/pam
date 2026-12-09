<?php

declare(strict_types=1);

namespace Nimbus\Audit\Console;

use Nimbus\Audit\AuditLog;
use Nimbus\Console\Command;

/** @internal */
final class PruneCommand extends Command
{
    protected $signature = 'audit:prune {--days=365 : Keep the entries of the last N days} {--log= : Only this log}';

    protected $description = 'Deletes the activity log entries older than the retention period.';

    public function handle(): int
    {
        $container = $this->app()->container();
        $log = $container->has(AuditLog::class) ? $container->get(AuditLog::class) : null;
        if (!$log instanceof AuditLog) {
            $this->error('AuditLog is not bound: register ArcanoServiceProvider (or bind Nimbus\\Audit\\AuditLog).');
            return self::FAILURE;
        }
        $days = $this->option('days');
        if (!is_string($days) || preg_match('/^[1-9]\d{0,5}$/D', $days) !== 1) {
            $this->error('--days must be a positive number of days.');
            return self::INVALID;
        }
        $only = $this->option('log');
        $deleted = $log->prune((int) $days, is_string($only) && $only !== '' ? $only : null);
        $this->info("Deleted {$deleted} activity log entries older than {$days} days.");
        return self::SUCCESS;
    }
}
