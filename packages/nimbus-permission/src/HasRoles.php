<?php

declare(strict_types=1);

namespace Nimbus\Permission;

/**
 * Role and permission helpers for the application's user entity, through the default
 * `Permissions` (set by `PermissionServiceProvider`). The subject is `authIdentifier()` when
 * the entity has one (`Nimbus\Auth\AuthUser`), otherwise `{short class name}:{id}` in lower
 * case (`user:42`): it must match the `Principal::identifier()` of the user's tokens for the
 * Gate and the middleware to see the same roles. Override `permissionSubject()` otherwise.
 */
trait HasRoles
{
    public function permissionSubject(): string
    {
        if (method_exists($this, 'authIdentifier')) {
            $identifier = $this->authIdentifier();
            if (is_string($identifier) && $identifier !== '') {
                return $identifier;
            }
        }
        $id = get_object_vars($this)['id'] ?? null;
        if (!is_int($id) && !is_string($id) || $id === '') {
            throw new \LogicException(static::class . ' needs an id, authIdentifier() or permissionSubject() for roles.');
        }
        $class = static::class;
        return strtolower(substr($class, (int) strrpos('\\' . $class, '\\'))) . ':' . $id;
    }

    /** @param string|list<string> $roles */
    public function assignRole(string|array $roles, ?string $team = null): static
    {
        Permissions::default()->assignRole($this->permissionSubject(), $roles, $team);
        return $this;
    }

    /** @param string|list<string> $roles */
    public function removeRole(string|array $roles, ?string $team = null): static
    {
        Permissions::default()->removeRole($this->permissionSubject(), $roles, $team);
        return $this;
    }

    /** @param list<string> $roles */
    public function syncRoles(array $roles, ?string $team = null): static
    {
        Permissions::default()->syncRoles($this->permissionSubject(), $roles, $team);
        return $this;
    }

    /** @param string|list<string> $permissions */
    public function givePermissionTo(string|array $permissions, ?string $team = null): static
    {
        Permissions::default()->givePermissionTo($this->permissionSubject(), $permissions, $team);
        return $this;
    }

    /** @param string|list<string> $permissions */
    public function revokePermissionTo(string|array $permissions, ?string $team = null): static
    {
        Permissions::default()->revokePermissionTo($this->permissionSubject(), $permissions, $team);
        return $this;
    }

    /** @param string|list<string> $roles Whether the entity has any of them. */
    public function hasRole(string|array $roles, ?string $team = null): bool
    {
        return Permissions::default()->hasRole($this->permissionSubject(), $roles, $team);
    }

    /** @param list<string> $roles */
    public function hasAllRoles(array $roles, ?string $team = null): bool
    {
        return Permissions::default()->hasAllRoles($this->permissionSubject(), $roles, $team);
    }

    public function hasPermissionTo(string $permission, ?string $team = null): bool
    {
        return Permissions::default()->hasPermission($this->permissionSubject(), $permission, $team);
    }

    /** @param list<string> $permissions */
    public function hasAnyPermission(array $permissions, ?string $team = null): bool
    {
        return Permissions::default()->hasAnyPermission($this->permissionSubject(), $permissions, $team);
    }

    /** @return list<string> */
    public function getRoleNames(?string $team = null): array
    {
        return Permissions::default()->rolesOf($this->permissionSubject(), $team);
    }

    /** @return list<string> Direct permissions and those of the roles. */
    public function getAllPermissions(?string $team = null): array
    {
        return Permissions::default()->permissionsOf($this->permissionSubject(), $team);
    }
}
