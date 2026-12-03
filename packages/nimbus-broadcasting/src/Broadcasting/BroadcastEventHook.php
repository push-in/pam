<?php

declare(strict_types=1);

namespace Nimbus\Broadcasting;

use Nimbus\Container\Container;
use Nimbus\Events\EventHook;
use Nimbus\Events\EventHooks;
use Nimbus\Jobs\JobDispatcher;

/**
 * Hands `ShouldBroadcast` events to the bound `BroadcastManager` once their listeners ran
 * (queued through the bound `JobDispatcher` unless they implement `ShouldBroadcastNow`).
 */
final class BroadcastEventHook implements EventHook
{
    /** Registers the hook in the container's `EventHooks` (once). */
    public static function register(Container $container): void
    {
        EventHooks::of($container)->add(new self());
    }

    public function dispatched(object $event, Container $container): void
    {
        if (!$event instanceof ShouldBroadcast || !$container->has(BroadcastManager::class)) {
            return;
        }
        $broadcasts = $container->get(BroadcastManager::class);
        if (!$broadcasts instanceof BroadcastManager) {
            return;
        }
        $jobs = $container->has(JobDispatcher::class) ? $container->get(JobDispatcher::class) : null;
        $broadcasts->dispatch($event, $jobs instanceof JobDispatcher ? $jobs : null);
    }
}
