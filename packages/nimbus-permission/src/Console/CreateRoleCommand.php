<?php

declare(strict_types=1);

namespace Nimbus\Permission\Console;

/** @internal */
final class CreateRoleCommand extends PermissionCommand
{
    protected $signature = 'permission:create-role {name : Role name} {permissions?* : Permissions to give the role} {--team= : Team of the role (global without it)}';

    protected $description = 'Creates a role, optionally with permissions (created when missing).';

    public function handle(): int
    {
        $name = $this->stringArgument('name');
        $role = $this->permissions()->createRole($name, $this->teamOption(), $this->listArgument('permissions'));
        $this->info("Role {$role->name} (#{$role->id}" . ($role->team === '' ? '' : ", team {$role->team}") . ') is ready.');
        return self::SUCCESS;
    }
}
