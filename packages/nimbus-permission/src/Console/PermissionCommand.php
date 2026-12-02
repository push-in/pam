<?php

declare(strict_types=1);

namespace Nimbus\Permission\Console;

use Nimbus\Console\Command;
use Nimbus\Permission\Permissions;

/** @internal Base of the permission:* commands. */
abstract class PermissionCommand extends Command
{
    protected function permissions(): Permissions
    {
        $permissions = $this->app()->container()->has(Permissions::class)
            ? $this->app()->container()->get(Permissions::class)
            : null;
        return $permissions instanceof Permissions ? $permissions : throw new \RuntimeException(
            'Permissions is not bound: register ArcanoServiceProvider (or bind Nimbus\\Permission\\Permissions).',
        );
    }

    protected function stringArgument(string $name): string
    {
        $value = $this->argument($name);
        return is_string($value) ? $value : '';
    }

    /** @return list<string> */
    protected function listArgument(string $name): array
    {
        $value = $this->argument($name);
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    protected function teamOption(): string
    {
        $team = $this->option('team');
        return is_string($team) ? $team : Permissions::GLOBAL;
    }
}
