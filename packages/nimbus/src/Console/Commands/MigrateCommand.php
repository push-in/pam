<?php

declare(strict_types=1);

namespace Nimbus\Console\Commands;

use Nimbus\Console\Command;

/** @internal Built-in command of bin/nimbus. */
final class MigrateCommand extends Command
{
    use UsesMigrations;

    /**
     * `migrate` is an alias: symfony/console 8.2 collapses the commands below a
     * registered command's name into its line of `list`, which would hide
     * migrate:status and migrate:rollback.
     */
    protected $signature = 'migrate:run {--force : Accepted for Laravel scripts; Nimbus never prompts}';

    protected $aliases = ['migrate'];

    protected $description = 'Runs the pending Arcano migrations.';

    public function handle(): int
    {
        $done = $this->migrations()->migrate();
        $this->info($done === [] ? 'Database is already up to date.' : 'Migrated: ' . implode(', ', $done));
        return self::SUCCESS;
    }
}
