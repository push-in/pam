<?php

declare(strict_types=1);

namespace Nimbus\Events;

use Nimbus\Container\Container;

/**
 * Runs after the listeners of every event the `SyncEventDispatcher` dispatches. Packages
 * register one in `EventHooks` to act on whole families of events (an interface such as
 * `Broadcasting\ShouldBroadcast`, an audit trail) without a listener per event class.
 */
interface EventHook
{
    public function dispatched(object $event, Container $container): void;
}
