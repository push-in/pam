<?php

declare(strict_types=1);

namespace Nimbus\Permission\Console;

/** @internal */
final class AssignRoleCommand extends PermissionCommand
{
    protected $signature = 'permission:assign-role {subject : Principal identifier, such as user:42} {role : Role name} {--team= : Team of the assignment (global without it)}';

    protected $description = 'Assigns a role to a subject.';

    public function handle(): int
    {
        $subject = $this->stringArgument('subject');
        $role = $this->stringArgument('role');
        $this->permissions()->assignRole($subject, $role, $this->teamOption());
        $this->info("{$subject} has the role {$role}.");
        return self::SUCCESS;
    }
}
