<?php

declare(strict_types=1);

namespace Nimbus\Permission\Console;

/** @internal */
final class CacheResetCommand extends PermissionCommand
{
    protected $signature = 'permission:cache-reset';

    protected $description = 'Invalidates the cached roles and permissions of every worker.';

    public function handle(): int
    {
        $this->permissions()->forgetCachedPermissions();
        $this->info('Permission cache reset.');
        return self::SUCCESS;
    }
}
