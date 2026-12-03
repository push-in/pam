<?php

declare(strict_types=1);

namespace Nimbus\Permission;

use Nimbus\Container\Container;

/**
 * The team of the current request for team-scoped roles and permissions. Set it once per
 * request (a middleware that reads the team from the route or the token) with
 * `TeamContext::set($container, $teamId)`; it lives in the request scope, so it never leaks
 * into the next request of the worker. Without one, only global assignments apply.
 */
final readonly class TeamContext
{
    public function __construct(public string $team)
    {
        if ($team === '' || strlen($team) > 191) {
            throw new \InvalidArgumentException('A team identifier has 1 to 191 characters.');
        }
    }

    public static function set(Container $container, string $team): void
    {
        $container->scopedInstance(self::class, new self($team));
    }

    /** The current request's team, or null outside a request or without one. */
    public static function current(Container $container): ?string
    {
        $context = $container->scopedValue(self::class);
        return $context instanceof self ? $context->team : null;
    }
}
