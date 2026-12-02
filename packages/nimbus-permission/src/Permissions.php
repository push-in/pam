<?php

declare(strict_types=1);

namespace Nimbus\Permission;

use Arcano\Database\DatabaseInterface;
use Arcano\Database\Injection\Parameter;
use Nimbus\Cache\Repository;
use Nimbus\Container\Container;
use Nimbus\Container\ContainerState;
use Nimbus\Database\ArcanoDatabaseProvider;

/**
 * Roles and permissions of principals, stored in the tables of `PermissionTablesMigration`.
 *
 * A principal is addressed by its subject (`user:42`, the identifier of its tokens). Roles
 * carry permissions; a subject gets roles and direct permissions, globally or inside a team.
 * With a team (the `$team` argument, or the request's `TeamContext`), the subject's global
 * assignments and those of that team apply; without one, only the global ones.
 *
 * Reads are cached per request (in the request scope, never across requests of the worker)
 * and, with a `$cache` repository shared by the workers, for `$cacheSeconds` across requests.
 * Every change made through this class invalidates both: the shared entries are keyed by a
 * version that each change increments. Changes written to the tables by other means need
 * `forgetCachedPermissions()`.
 */
final class Permissions
{
    public const string GLOBAL = '';

    private const string MEMO = self::class . '#request';

    private const string VERSION_KEY = 'nimbus-permission:version';

    private static ?self $default = null;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /** @param (\Closure(): int)|null $clock */
    public function __construct(
        private readonly ArcanoDatabaseProvider|DatabaseInterface $database,
        private readonly ?Container $container = null,
        private readonly ?Repository $cache = null,
        private readonly int $cacheSeconds = 300,
        private readonly ?string $connection = null,
        ?\Closure $clock = null,
    ) {
        if ($cacheSeconds < 1) {
            throw new \InvalidArgumentException('The permission cache lifetime must be positive.');
        }
        $this->clock = $clock ?? time(...);
    }

    /** The instance `HasRoles` uses; the service provider sets it at boot. */
    public static function setDefault(?self $permissions): void
    {
        self::$default = $permissions;
    }

    public static function default(): self
    {
        return self::$default ?? throw new \LogicException(
            'No default Permissions: register PermissionServiceProvider or call Permissions::setDefault().',
        );
    }

    public function createPermission(string $name): void
    {
        $this->ensurePermission(self::name($name));
    }

    public function deletePermission(string $name): bool
    {
        $id = $this->permissionId(self::name($name));
        if ($id === null) {
            return false;
        }
        $db = $this->db();
        $db->transaction(static function () use ($db, $id): void {
            $db->delete('role_has_permissions', ['permission_id' => $id])->run();
            $db->delete('model_has_permissions', ['permission_id' => $id])->run();
            $db->delete('permissions', ['id' => $id])->run();
        });
        $this->forgetCachedPermissions();
        return true;
    }

    /** @return list<string> Every permission name, sorted. */
    public function permissions(): array
    {
        $names = [];
        foreach (self::rows($this->db()->select(['name'])->from('permissions')->orderBy('name')->fetchAll()) as $row) {
            $names[] = self::string($row['name'] ?? null);
        }
        return $names;
    }

    /**
     * Creates the role (once) and gives it `$permissions`, created when missing.
     *
     * @param list<string> $permissions
     */
    public function createRole(string $name, string $team = self::GLOBAL, array $permissions = []): Role
    {
        $name = self::name($name);
        $team = self::teamId($team);
        $role = $this->findRole($name, $team);
        if ($role === null) {
            try {
                $this->db()->insert('roles')->values(['name' => $name, 'team_id' => $team, 'created_at' => ($this->clock)()])->run();
            } catch (\Throwable $error) {
                // A concurrent creation won the unique key.
                if ($this->findRole($name, $team) === null) {
                    throw $error;
                }
            }
            $role = $this->findRole($name, $team) ?? throw new \LogicException("The role {$name} was not stored.");
        }
        if ($permissions !== []) {
            $this->givePermissionToRole($name, $permissions, $team);
        }
        $this->forgetCachedPermissions();
        return $role;
    }

    public function findRole(string $name, string $team = self::GLOBAL): ?Role
    {
        $row = self::rows($this->db()->select(['id', 'name', 'team_id'])->from('roles')
            ->where('name', $name)->where('team_id', $team)->limit(1)->fetchAll())[0] ?? null;
        return $row === null ? null : self::role($row);
    }

    /**
     * Every role, or the global ones and those of `$team`.
     *
     * @return list<Role>
     */
    public function roles(?string $team = null): array
    {
        $query = $this->db()->select(['id', 'name', 'team_id'])->from('roles')->orderBy('team_id')->orderBy('name');
        if ($team !== null) {
            $query->where('team_id', 'IN', new Parameter(array_values(array_unique([self::GLOBAL, $team]))));
        }
        $roles = [];
        foreach (self::rows($query->fetchAll()) as $row) {
            $roles[] = self::role($row);
        }
        return $roles;
    }

    public function deleteRole(string $name, string $team = self::GLOBAL): bool
    {
        $role = $this->findRole(self::name($name), self::teamId($team));
        if ($role === null) {
            return false;
        }
        $db = $this->db();
        $db->transaction(static function () use ($db, $role): void {
            $db->delete('role_has_permissions', ['role_id' => $role->id])->run();
            $db->delete('model_has_roles', ['role_id' => $role->id])->run();
            $db->delete('roles', ['id' => $role->id])->run();
        });
        $this->forgetCachedPermissions();
        return true;
    }

    /** @param string|list<string> $permissions Created when missing. */
    public function givePermissionToRole(string $role, string|array $permissions, string $team = self::GLOBAL): void
    {
        $roleId = $this->requireRole($role, self::teamId($team))->id;
        $db = $this->db();
        foreach ((array) $permissions as $permission) {
            $permissionId = $this->ensurePermission(self::name($permission));
            $exists = $db->select(['role_id'])->from('role_has_permissions')
                ->where('role_id', $roleId)->where('permission_id', $permissionId)->limit(1)->fetchAll() !== [];
            if (!$exists) {
                $this->insertIgnoringDuplicate('role_has_permissions', ['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }
        $this->forgetCachedPermissions();
    }

    /** @param string|list<string> $permissions */
    public function revokePermissionFromRole(string $role, string|array $permissions, string $team = self::GLOBAL): void
    {
        $roleId = $this->requireRole($role, self::teamId($team))->id;
        foreach ((array) $permissions as $permission) {
            $permissionId = $this->permissionId(self::name($permission));
            if ($permissionId !== null) {
                $this->db()->delete('role_has_permissions', ['role_id' => $roleId, 'permission_id' => $permissionId])->run();
            }
        }
        $this->forgetCachedPermissions();
    }

    /** @return list<string> The role's permissions, sorted. */
    public function permissionsOfRole(string $role, string $team = self::GLOBAL): array
    {
        $roleId = $this->requireRole($role, self::teamId($team))->id;
        return $this->rolePermissions([$roleId]);
    }

    /**
     * Assigns roles to the subject in a team (the argument, or the request's `TeamContext`),
     * or globally (`Permissions::GLOBAL`, or no team at all). A role must be global or belong
     * to that team.
     *
     * @param string|list<string> $roles
     */
    public function assignRole(string $subject, string|array $roles, ?string $team = null): void
    {
        $subject = self::subject($subject);
        $team = $this->team($team);
        foreach ((array) $roles as $role) {
            $roleId = $this->assignableRole($role, $team)->id;
            $exists = $this->db()->select(['role_id'])->from('model_has_roles')
                ->where('role_id', $roleId)->where('subject', $subject)->where('team_id', $team)->limit(1)->fetchAll() !== [];
            if (!$exists) {
                $this->insertIgnoringDuplicate('model_has_roles', ['role_id' => $roleId, 'subject' => $subject, 'team_id' => $team]);
            }
        }
        $this->forgetCachedPermissions();
    }

    /** @param string|list<string> $roles */
    public function removeRole(string $subject, string|array $roles, ?string $team = null): void
    {
        $subject = self::subject($subject);
        $team = $this->team($team);
        foreach ((array) $roles as $role) {
            $found = $this->findRole(self::name($role), $team) ?? $this->findRole(self::name($role));
            if ($found !== null) {
                $this->db()->delete('model_has_roles', ['role_id' => $found->id, 'subject' => $subject, 'team_id' => $team])->run();
            }
        }
        $this->forgetCachedPermissions();
    }

    /**
     * Replaces the subject's roles in the team (or the global ones) with `$roles`.
     *
     * @param list<string> $roles
     */
    public function syncRoles(string $subject, array $roles, ?string $team = null): void
    {
        $subject = self::subject($subject);
        $team = $this->team($team);
        $ids = [];
        foreach ($roles as $role) {
            $ids[] = $this->assignableRole($role, $team)->id;
        }
        $db = $this->db();
        $db->transaction(static function () use ($db, $subject, $team, $ids): void {
            $db->delete('model_has_roles', ['subject' => $subject, 'team_id' => $team])->run();
            foreach (array_unique($ids) as $id) {
                $db->insert('model_has_roles')->values(['role_id' => $id, 'subject' => $subject, 'team_id' => $team])->run();
            }
        });
        $this->forgetCachedPermissions();
    }

    /** @param string|list<string> $permissions Created when missing. */
    public function givePermissionTo(string $subject, string|array $permissions, ?string $team = null): void
    {
        $subject = self::subject($subject);
        $team = $this->team($team);
        foreach ((array) $permissions as $permission) {
            $id = $this->ensurePermission(self::name($permission));
            $exists = $this->db()->select(['permission_id'])->from('model_has_permissions')
                ->where('permission_id', $id)->where('subject', $subject)->where('team_id', $team)->limit(1)->fetchAll() !== [];
            if (!$exists) {
                $this->insertIgnoringDuplicate('model_has_permissions', ['permission_id' => $id, 'subject' => $subject, 'team_id' => $team]);
            }
        }
        $this->forgetCachedPermissions();
    }

    /** @param string|list<string> $permissions */
    public function revokePermissionTo(string $subject, string|array $permissions, ?string $team = null): void
    {
        $subject = self::subject($subject);
        $team = $this->team($team);
        foreach ((array) $permissions as $permission) {
            $id = $this->permissionId(self::name($permission));
            if ($id !== null) {
                $this->db()->delete('model_has_permissions', ['permission_id' => $id, 'subject' => $subject, 'team_id' => $team])->run();
            }
        }
        $this->forgetCachedPermissions();
    }

    /** @return list<string> The subject's role names in the team (with its global ones), sorted. */
    public function rolesOf(string $subject, ?string $team = null): array
    {
        return $this->resolve(self::subject($subject), $this->team($team))['roles'];
    }

    /** @return list<string> The subject's permissions, direct and through roles, sorted. */
    public function permissionsOf(string $subject, ?string $team = null): array
    {
        return $this->resolve(self::subject($subject), $this->team($team))['permissions'];
    }

    /** @param string|list<string> $roles Whether the subject has any of them. */
    public function hasRole(string $subject, string|array $roles, ?string $team = null): bool
    {
        return array_intersect((array) $roles, $this->rolesOf($subject, $team)) !== [];
    }

    /** @param list<string> $roles */
    public function hasAllRoles(string $subject, array $roles, ?string $team = null): bool
    {
        return array_diff($roles, $this->rolesOf($subject, $team)) === [];
    }

    public function hasPermission(string $subject, string $permission, ?string $team = null): bool
    {
        return in_array($permission, $this->permissionsOf($subject, $team), true);
    }

    /** @param list<string> $permissions */
    public function hasAnyPermission(string $subject, array $permissions, ?string $team = null): bool
    {
        return array_intersect($permissions, $this->permissionsOf($subject, $team)) !== [];
    }

    /** Drops the request cache and, with a shared cache, every worker's cached entries. */
    public function forgetCachedPermissions(): void
    {
        $this->cache?->increment(self::VERSION_KEY);
        if ($this->requestScoped()) {
            $this->container?->scopedInstance(self::MEMO, null);
        }
    }

    /** @return array{roles: list<string>, permissions: list<string>} */
    private function resolve(string $subject, string $team): array
    {
        $stored = $this->requestScoped() ? $this->container?->scopedValue(self::MEMO) : null;
        /** @var array{version?: int, entries?: array<string, array{roles: list<string>, permissions: list<string>}>} $memo */
        $memo = is_array($stored) ? $stored : [];
        $key = $subject . "\0" . $team;
        $entry = $memo['entries'][$key] ?? null;
        if ($entry !== null) {
            return $entry;
        }
        if ($this->cache !== null) {
            $version = $memo['version'] ?? null;
            if ($version === null) {
                $stored = $this->cache->get(self::VERSION_KEY, 0);
                $version = is_numeric($stored) ? (int) $stored : 0;
                $memo['version'] = $version;
            }
            $sharedKey = 'nimbus-permission:' . $version . ':' . hash('sha256', $key);
            $cached = $this->cache->get($sharedKey);
            $entry = self::entry($cached) ?? $this->load($subject, $team);
            if ($cached === null) {
                $this->cache->put($sharedKey, $entry, $this->cacheSeconds);
            }
        } else {
            $entry = $this->load($subject, $team);
        }
        if ($this->requestScoped()) {
            $memo['entries'] ??= [];
            $memo['entries'][$key] = $entry;
            $this->container?->scopedInstance(self::MEMO, $memo);
        }
        return $entry;
    }

    /** @return array{roles: list<string>, permissions: list<string>} */
    private function load(string $subject, string $team): array
    {
        $teams = new Parameter(array_values(array_unique([self::GLOBAL, $team])));
        $db = $this->db();
        $roles = [];
        $roleIds = [];
        $rows = self::rows($db->select(['roles.id', 'roles.name'])->from('model_has_roles')
            ->innerJoin('roles')->on('roles.id', 'model_has_roles.role_id')
            ->where('model_has_roles.subject', $subject)
            ->where('model_has_roles.team_id', 'IN', $teams)
            ->fetchAll());
        foreach ($rows as $row) {
            $roleIds[] = self::int($row['id'] ?? null);
            $roles[] = self::string($row['name'] ?? null);
        }
        $permissions = $roleIds === [] ? [] : $this->rolePermissions($roleIds);
        $rows = self::rows($db->select(['permissions.name'])->from('model_has_permissions')
            ->innerJoin('permissions')->on('permissions.id', 'model_has_permissions.permission_id')
            ->where('model_has_permissions.subject', $subject)
            ->where('model_has_permissions.team_id', 'IN', $teams)
            ->fetchAll());
        foreach ($rows as $row) {
            $permissions[] = self::string($row['name'] ?? null);
        }
        $roles = array_values(array_unique($roles));
        $permissions = array_values(array_unique($permissions));
        sort($roles);
        sort($permissions);
        return ['roles' => $roles, 'permissions' => $permissions];
    }

    /**
     * @param list<int> $roleIds
     * @return list<string>
     */
    private function rolePermissions(array $roleIds): array
    {
        $rows = self::rows($this->db()->select(['permissions.name'])->from('role_has_permissions')
            ->innerJoin('permissions')->on('permissions.id', 'role_has_permissions.permission_id')
            ->where('role_has_permissions.role_id', 'IN', new Parameter($roleIds))
            ->fetchAll());
        $names = [];
        foreach ($rows as $row) {
            $names[] = self::string($row['name'] ?? null);
        }
        $names = array_values(array_unique($names));
        sort($names);
        return $names;
    }

    private function permissionId(string $name): ?int
    {
        $row = self::rows($this->db()->select(['id'])->from('permissions')->where('name', $name)->limit(1)->fetchAll())[0] ?? null;
        return $row === null ? null : self::int($row['id'] ?? null);
    }

    private function ensurePermission(string $name): int
    {
        $id = $this->permissionId($name);
        if ($id !== null) {
            return $id;
        }
        $this->insertIgnoringDuplicate('permissions', ['name' => $name, 'created_at' => ($this->clock)()]);
        $this->forgetCachedPermissions();
        return $this->permissionId($name) ?? throw new \LogicException("The permission {$name} was not stored.");
    }

    private function requireRole(string $name, string $team): Role
    {
        return $this->findRole(self::name($name), $team)
            ?? throw new \InvalidArgumentException("There is no role named {$name}" . ($team === '' ? '.' : " in team {$team}."));
    }

    /** A role of the team or a global one, as assignments inside a team allow. */
    private function assignableRole(string $name, string $team): Role
    {
        $name = self::name($name);
        return ($team === self::GLOBAL ? null : $this->findRole($name, $team))
            ?? $this->findRole($name)
            ?? throw new \InvalidArgumentException("There is no role named {$name}" . ($team === '' ? '.' : " for team {$team}."));
    }

    /**
     * Inserts the row unless an identical key exists (a concurrent insert lost the race);
     * inside an open transaction the failed insert runs in a savepoint so the transaction stays usable.
     *
     * @param array<string, int|string> $values
     */
    private function insertIgnoringDuplicate(string $table, array $values): void
    {
        $db = $this->db();
        try {
            $db->transaction(static fn (): mixed => $db->insert($table)->values($values)->run());
        } catch (\Throwable $error) {
            $query = $db->select(array_keys($values))->from($table);
            foreach ($values as $column => $value) {
                if ($column !== 'created_at') {
                    $query->where($column, $value);
                }
            }
            if ($query->limit(1)->fetchAll() === []) {
                throw $error;
            }
        }
    }

    private function team(?string $team): string
    {
        if ($team !== null) {
            return self::teamId($team);
        }
        return $this->container === null ? self::GLOBAL : (TeamContext::current($this->container) ?? self::GLOBAL);
    }

    private function requestScoped(): bool
    {
        return $this->container !== null
            && $this->container->diagnostics()['state'] === ContainerState::RequestActive->value;
    }

    private function db(): DatabaseInterface
    {
        return $this->database instanceof ArcanoDatabaseProvider
            ? $this->database->database($this->connection)
            : $this->database;
    }

    /** @return array{roles: list<string>, permissions: list<string>}|null */
    private static function entry(mixed $value): ?array
    {
        if (!is_array($value) || !is_array($value['roles'] ?? null) || !is_array($value['permissions'] ?? null)) {
            return null;
        }
        return [
            'roles' => array_values(array_filter($value['roles'], is_string(...))),
            'permissions' => array_values(array_filter($value['permissions'], is_string(...))),
        ];
    }

    /**
     * @param array<mixed> $rows
     * @return list<array<array-key, mixed>>
     */
    private static function rows(array $rows): array
    {
        return array_values(array_filter($rows, is_array(...)));
    }

    /** @param array<array-key, mixed> $row */
    private static function role(array $row): Role
    {
        return new Role(self::int($row['id'] ?? null), self::string($row['name'] ?? null), self::string($row['team_id'] ?? null));
    }

    private static function name(string $name): string
    {
        $name = trim($name);
        if ($name === '' || strlen($name) > 191) {
            throw new \InvalidArgumentException('Role and permission names have 1 to 191 characters.');
        }
        return $name;
    }

    private static function teamId(string $team): string
    {
        if (strlen($team) > 191) {
            throw new \InvalidArgumentException('A team identifier has up to 191 characters.');
        }
        return $team;
    }

    private static function subject(string $subject): string
    {
        if ($subject === '' || strlen($subject) > 191) {
            throw new \InvalidArgumentException('A subject has 1 to 191 characters.');
        }
        return $subject;
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
