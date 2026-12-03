<?php

declare(strict_types=1);

namespace Nimbus\Broadcasting;

use Nimbus\App;
use Pam\Contracts\Http\ApplicationInterface;
use Pam\Contracts\Package\ServiceProviderInterface;

/**
 * Discovered from composer.json (`extra.pam.providers`): makes the event dispatcher
 * broadcast `ShouldBroadcast` events through the bound `BroadcastManager`. With
 * `new App(discoverPackages: false)`, register it with `$app->provider(...)` or call
 * `BroadcastManager::install($app)`.
 */
final class BroadcastingServiceProvider implements ServiceProviderInterface
{
    public function register(ApplicationInterface $application): void
    {
        if ($application instanceof App) {
            BroadcastEventHook::register($application->container());
        }
    }

    public function boot(ApplicationInterface $application): void
    {
    }
}
