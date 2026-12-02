<?php

declare(strict_types=1);

namespace Nimbus\Permission;

use Arcano\Migrations\Migration;

/**
 * Creates `permissions`, `roles`, `role_has_permissions`, `model_has_roles` and
 * `model_has_permissions`. Publish it with
 * `ArcanoMigrationManager::publish('create_permission_tables', PermissionTablesMigration::class)`.
 *
 * `subject` is the identifier of the principal (`user:42`, the `Principal::identifier()` of
 * the user's tokens). `team_id` is `''` for global roles and assignments, otherwise the team
 * identifier; it is never null, so the unique keys hold on every database.
 */
final class PermissionTablesMigration extends Migration
{
    public function up(): void
    {
        $this->table('permissions')
            ->addColumn('id', 'primary')
            ->addColumn('name', 'string', ['nullable' => false, 'size' => 191])
            ->addColumn('created_at', 'bigInteger', ['nullable' => false])
            ->addIndex(['name'], ['unique' => true])
            ->create();

        $this->table('roles')
            ->addColumn('id', 'primary')
            ->addColumn('name', 'string', ['nullable' => false, 'size' => 191])
            ->addColumn('team_id', 'string', ['nullable' => false, 'size' => 191, 'defaultValue' => ''])
            ->addColumn('created_at', 'bigInteger', ['nullable' => false])
            ->addIndex(['team_id', 'name'], ['unique' => true])
            ->create();

        $this->table('role_has_permissions')
            ->addColumn('role_id', 'integer', ['nullable' => false])
            ->addColumn('permission_id', 'integer', ['nullable' => false])
            ->addIndex(['permission_id'])
            ->setPrimaryKeys(['role_id', 'permission_id'])
            ->create();

        $this->table('model_has_roles')
            ->addColumn('role_id', 'integer', ['nullable' => false])
            ->addColumn('subject', 'string', ['nullable' => false, 'size' => 191])
            ->addColumn('team_id', 'string', ['nullable' => false, 'size' => 191, 'defaultValue' => ''])
            ->addIndex(['subject', 'team_id'])
            ->addIndex(['role_id'])
            ->setPrimaryKeys(['role_id', 'subject', 'team_id'])
            ->create();

        $this->table('model_has_permissions')
            ->addColumn('permission_id', 'integer', ['nullable' => false])
            ->addColumn('subject', 'string', ['nullable' => false, 'size' => 191])
            ->addColumn('team_id', 'string', ['nullable' => false, 'size' => 191, 'defaultValue' => ''])
            ->addIndex(['subject', 'team_id'])
            ->addIndex(['permission_id'])
            ->setPrimaryKeys(['permission_id', 'subject', 'team_id'])
            ->create();
    }

    public function down(): void
    {
        $this->table('model_has_permissions')->drop();
        $this->table('model_has_roles')->drop();
        $this->table('role_has_permissions')->drop();
        $this->table('roles')->drop();
        $this->table('permissions')->drop();
    }
}
