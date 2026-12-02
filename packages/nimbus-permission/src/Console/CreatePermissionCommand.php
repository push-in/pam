<?php

declare(strict_types=1);

namespace Nimbus\Permission\Console;

/** @internal */
final class CreatePermissionCommand extends PermissionCommand
{
    protected $signature = 'permission:create-permission {name : Permission name}';

    protected $description = 'Creates a permission.';

    public function handle(): int
    {
        $name = $this->stringArgument('name');
        $this->permissions()->createPermission($name);
        $this->info("Permission {$name} is ready.");
        return self::SUCCESS;
    }
}
