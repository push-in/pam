<?php

declare(strict_types=1);

namespace Nimbus\Permission;

use Nimbus\Auth\Abilities;
use Nimbus\Auth\Gate;
use Nimbus\Auth\Principal;
use Nimbus\Auth\TokenPrincipal;
use Nimbus\Container\Container;

/**
 * The Gate `before()` hook: a principal whose roles or direct permissions include a
 * permission named like the ability is allowed, so `can('posts.edit')` routes,
 * `Gate::allows('posts.edit')` and the `permission:` middleware read the same tables. Without
 * that permission the hook abstains and the Gate goes on with policies and definitions.
 *
 * A token principal also needs a token ability (scope) that covers the permission (`*`,
 * `posts.*` or the name itself): a role never widens what a narrowly scoped token may do.
 */
final readonly class PermissionGate
{
    /** @param \Closure(): ?Permissions $permissions Resolved on the first check. */
    private function __construct(private \Closure $permissions)
    {
    }

    /** Adds the hook to the Gate, reading the `Permissions` bound in the container. */
    public static function install(Gate $gate, Container $container): void
    {
        $hook = new self(static function () use ($container): ?Permissions {
            if (!$container->has(Permissions::class)) {
                return null;
            }
            $permissions = $container->get(Permissions::class);
            return $permissions instanceof Permissions ? $permissions : null;
        });
        $gate->before($hook->decide(...));
    }

    /** @param list<mixed> $arguments */
    public function decide(Principal $principal, string $ability, array $arguments = []): ?bool
    {
        $identifier = $principal->identifier();
        if ($identifier === '' || strlen($identifier) > 191) {
            return null;
        }
        if ($principal instanceof TokenPrincipal && !Abilities::allows($principal->abilities, $ability)) {
            return null;
        }
        $permissions = ($this->permissions)();
        return $permissions !== null && $permissions->hasPermission($identifier, $ability) ? true : null;
    }
}
