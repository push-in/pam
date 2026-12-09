<?php

declare(strict_types=1);

namespace Nimbus\Audit;

use Arcano\Migrations\Migration;

/**
 * Creates `activity_log`. Publish it with
 * `ArcanoMigrationManager::publish('create_activity_log', AuditTablesMigration::class)`.
 * `properties` is JSON (`old`/`attributes` for entity changes, plus custom values);
 * `created_at` is Unix seconds.
 */
final class AuditTablesMigration extends Migration
{
    public function up(): void
    {
        $this->table('activity_log')
            ->addColumn('id', 'bigPrimary')
            ->addColumn('log_name', 'string', ['nullable' => false, 'size' => 64, 'defaultValue' => 'default'])
            ->addColumn('event', 'string', ['nullable' => true, 'size' => 64, 'defaultValue' => null])
            ->addColumn('description', 'text', ['nullable' => false])
            ->addColumn('subject_type', 'string', ['nullable' => true, 'size' => 191, 'defaultValue' => null])
            ->addColumn('subject_id', 'string', ['nullable' => true, 'size' => 64, 'defaultValue' => null])
            ->addColumn('causer', 'string', ['nullable' => true, 'size' => 191, 'defaultValue' => null])
            ->addColumn('properties', 'text', ['nullable' => false])
            ->addColumn('ip_address', 'string', ['nullable' => true, 'size' => 45, 'defaultValue' => null])
            ->addColumn('user_agent', 'string', ['nullable' => true, 'size' => 255, 'defaultValue' => null])
            ->addColumn('created_at', 'bigInteger', ['nullable' => false])
            ->addIndex(['subject_type', 'subject_id', 'created_at'])
            ->addIndex(['causer', 'created_at'])
            ->addIndex(['log_name', 'created_at'])
            ->addIndex(['created_at'])
            ->create();
    }

    public function down(): void
    {
        $this->table('activity_log')->drop();
    }
}
