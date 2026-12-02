<?php

declare(strict_types=1);

namespace Nimbus\Permission\Console;

/** @internal */
final class ShowCommand extends PermissionCommand
{
    protected $signature = 'permission:show {subject? : Show the roles and permissions of this subject} {--team= : Team to show}';

    protected $description = 'Lists the roles with their permissions, or what a subject has.';

    public function handle(): int
    {
        $permissions = $this->permissions();
        $team = $this->option('team');
        $team = is_string($team) ? $team : null;
        $subject = $this->stringArgument('subject');
        if ($subject !== '') {
            $this->table(['Roles', 'Permissions'], [[
                implode(', ', $permissions->rolesOf($subject, $team ?? '')),
                implode(', ', $permissions->permissionsOf($subject, $team ?? '')),
            ]]);
            return self::SUCCESS;
        }
        $rows = [];
        foreach ($permissions->roles($team) as $role) {
            $rows[] = [$role->name, $role->team === '' ? '(global)' : $role->team, implode(', ', $permissions->permissionsOfRole($role->name, $role->team))];
        }
        if ($rows === []) {
            $this->info('No roles.');
            return self::SUCCESS;
        }
        $this->table(['Role', 'Team', 'Permissions'], $rows);
        return self::SUCCESS;
    }
}
