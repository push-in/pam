<?php

declare(strict_types=1);

namespace Nimbus\Audit;

use Nimbus\App;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Pam\Contracts\Http\ApplicationInterface;
use Pam\Contracts\Package\ServiceProviderInterface;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

/**
 * Discovered from composer.json (`extra.pam.providers`): registers `audit:prune` and
 * `audit:scrub` (with symfony/console) and, at boot, binds an `AuditLog` over the
 * application's Arcano connections unless the application bound its own (bind one before
 * boot to record IP addresses or user agents), makes it the default of `activity()`, and
 * registers `AuditObserver` on the `ArcanoManager`. Without Arcano it does nothing.
 */
final class AuditServiceProvider implements ServiceProviderInterface
{
    public function register(ApplicationInterface $application): void
    {
        if ($application instanceof App && class_exists(SymfonyCommand::class)) {
            $application->commands([Console\PruneCommand::class, Console\ScrubCommand::class]);
        }
    }

    public function boot(ApplicationInterface $application): void
    {
        if (!$application instanceof App) {
            return;
        }
        $container = $application->container();
        $arcano = $container->has(ArcanoManager::class) ? $container->get(ArcanoManager::class) : null;
        if (!$container->has(AuditLog::class) && $container->has(ArcanoDatabaseProvider::class)) {
            $databases = $container->get(ArcanoDatabaseProvider::class);
            if ($databases instanceof ArcanoDatabaseProvider) {
                $container->instance(AuditLog::class, new AuditLog(
                    $databases,
                    $container,
                    $arcano instanceof ArcanoManager ? $arcano : null,
                ));
            }
        }
        $log = $container->has(AuditLog::class) ? $container->get(AuditLog::class) : null;
        if (!$log instanceof AuditLog) {
            return;
        }
        AuditLog::setDefault($log);
        if ($arcano instanceof ArcanoManager) {
            $arcano->observe(new AuditObserver($log));
        }
    }
}
