<?php

declare(strict_types=1);

namespace Nimbus\Audit\Console;

use Nimbus\Audit\AuditLog;
use Nimbus\Console\Command;

/** @internal */
final class ScrubCommand extends Command
{
    protected $signature = 'audit:scrub {--dry-run : Count the entries that would change, without writing}';

    protected $description = 'Removes secrets and applies the current exclusions and masks to the entity changes already in the activity log.';

    public function handle(): int
    {
        $container = $this->app()->container();
        $log = $container->has(AuditLog::class) ? $container->get(AuditLog::class) : null;
        if (!$log instanceof AuditLog) {
            $this->error('AuditLog is not bound: register ArcanoServiceProvider (or bind Nimbus\\Audit\\AuditLog).');
            return self::FAILURE;
        }
        $dryRun = $this->option('dry-run') === true;
        ['changed' => $changed, 'scanned' => $scanned] = $log->scrub($dryRun);
        $this->info($dryRun
            ? "{$changed} of {$scanned} activity log entries would change (dry run, nothing written)."
            : "Scrubbed {$changed} of {$scanned} activity log entries.");
        return self::SUCCESS;
    }
}
