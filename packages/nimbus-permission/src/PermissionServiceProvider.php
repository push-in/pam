<?php

declare(strict_types=1);

namespace Nimbus\Permission;

use Nimbus\App;
use Nimbus\Cache\Repository;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Pam\Contracts\Http\ApplicationInterface;
use Pam\Contracts\Package\ServiceProviderInterface;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

/**
 * Discovered from composer.json (`extra.pam.providers`):
 *
 * - registers the `role:`, `permission:` and `role_or_permission:` middleware aliases and the
 *   `permission:*` console commands (with symfony/console);
 * - at boot, binds `Permissions` over the application's `ArcanoDatabaseProvider` (and its
 *   `Cache\Repository`, when bound, as the shared cache) unless the application bound its own,
 *   makes it the default of `HasRoles`, and adds `PermissionGate` to the Gate.
 *
 * Without a database the Gate hook abstains, so installing the package changes nothing
 * until the tables exist and roles are assigned.
 */
final class PermissionServiceProvider implements ServiceProviderInterface
{
    public function register(ApplicationInterface $application): void
    {
        if (!$application instanceof App) {
            return;
        }
        $application
            ->aliasMiddleware('role', static fn (Container $container, array $roles): RoleMiddleware => new RoleMiddleware($container, $roles))
            ->aliasMiddleware('permission', static fn (Container $container, array $names): PermissionMiddleware => new PermissionMiddleware($container, $names))
            ->aliasMiddleware('role_or_permission', static fn (Container $container, array $names): RoleOrPermissionMiddleware => new RoleOrPermissionMiddleware($container, $names));
        if (class_exists(SymfonyCommand::class)) {
            $application->commands([
                Console\CreateRoleCommand::class,
                Console\CreatePermissionCommand::class,
                Console\AssignRoleCommand::class,
                Console\ShowCommand::class,
                Console\CacheResetCommand::class,
            ]);
        }
    }

    public function boot(ApplicationInterface $application): void
    {
        if (!$application instanceof App) {
            return;
        }
        $container = $application->container();
        if (!$container->has(Permissions::class) && $container->has(ArcanoDatabaseProvider::class)) {
            $databases = $container->get(ArcanoDatabaseProvider::class);
            $cache = $container->has(Repository::class) ? $container->get(Repository::class) : null;
            if ($databases instanceof ArcanoDatabaseProvider) {
                $container->instance(Permissions::class, new Permissions(
                    $databases,
                    $container,
                    $cache instanceof Repository ? $cache : null,
                ));
            }
        }
        $permissions = $container->has(Permissions::class) ? $container->get(Permissions::class) : null;
        if ($permissions instanceof Permissions) {
            Permissions::setDefault($permissions);
        }
        PermissionGate::install($application->gate(), $container);
    }
}
