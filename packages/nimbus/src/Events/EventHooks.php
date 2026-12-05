<?php

declare(strict_types=1);

namespace Nimbus\Events;

use Nimbus\Container\Container;

/**
 * The event hooks of one application container, run by `SyncEventDispatcher` in
 * registration order after the listeners. A hook class is registered once.
 */
final class EventHooks
{
    /** @var array<class-string<EventHook>, EventHook> */
    private array $hooks = [];

    /** The registry bound in the container, binding an empty one on first use. */
    public static function of(Container $container): self
    {
        if ($container->has(self::class)) {
            $hooks = $container->get(self::class);
            if ($hooks instanceof self) {
                return $hooks;
            }
        }
        $hooks = new self();
        $container->instance(self::class, $hooks);
        return $hooks;
    }

    public function add(EventHook $hook): self
    {
        $this->hooks[$hook::class] ??= $hook;
        return $this;
    }

    public function has(string $hook): bool
    {
        return isset($this->hooks[$hook]);
    }

    /** @return list<EventHook> */
    public function all(): array
    {
        return array_values($this->hooks);
    }
}
