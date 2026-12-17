<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor;

use Arcano\Migrations\Migration;

/**
 * Adds `two_factor_credentials.lock_count` (0.8.8): the locks in a row since the last right
 * code. Each lock lasts twice as long as the one before, up to `TwoFactor`'s
 * `$maxLockSeconds`. Every existing row starts at 0. Publish it after
 * `create_two_factor_tables` with
 * `ArcanoMigrationManager::publish('add_two_factor_lock_count', TwoFactorLockCountMigration::class)`.
 * Until it runs, every lock lasts `$lockSeconds`, as in 0.8.7.
 */
final class TwoFactorLockCountMigration extends Migration
{
    public function up(): void
    {
        $this->table('two_factor_credentials')
            ->addColumn('lock_count', 'integer', ['nullable' => false, 'defaultValue' => 0])
            ->update();
    }

    public function down(): void
    {
        $this->table('two_factor_credentials')
            ->dropColumn('lock_count')
            ->update();
    }
}
