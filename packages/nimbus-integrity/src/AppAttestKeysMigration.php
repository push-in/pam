<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

use Arcano\Migrations\Migration;

/**
 * Creates `app_attest_keys` for `DatabaseAppAttestKeyStore`: one row per attested key, with its
 * public key, environment and last assertion counter. Publish it with
 * `ArcanoMigrationManager::publish('create_app_attest_keys', AppAttestKeysMigration::class)`.
 * Times are Unix seconds.
 */
final class AppAttestKeysMigration extends Migration
{
    public function up(): void
    {
        $this->table('app_attest_keys')
            ->addColumn('key_id', 'string', ['nullable' => false, 'size' => 64])
            ->addColumn('public_key', 'text', ['nullable' => false])
            ->addColumn('environment', 'string', ['nullable' => false, 'size' => 16])
            ->addColumn('counter', 'bigInteger', ['nullable' => false, 'defaultValue' => 0])
            ->addColumn('created_at', 'bigInteger', ['nullable' => false])
            ->addColumn('last_used_at', 'bigInteger', ['nullable' => true, 'defaultValue' => null])
            ->setPrimaryKeys(['key_id'])
            ->create();
    }

    public function down(): void
    {
        $this->table('app_attest_keys')->drop();
    }
}
