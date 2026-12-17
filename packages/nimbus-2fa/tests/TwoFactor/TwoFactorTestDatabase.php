<?php

declare(strict_types=1);

namespace Nimbus\Tests\TwoFactor;

use Nimbus\Auth\AuthTablesMigration;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoMigrationManager;
use Nimbus\Tests\Database\ArcanoTestDatabase;
use Nimbus\TwoFactor\TwoFactorLockCountMigration;
use Nimbus\TwoFactor\TwoFactorTablesMigration;
use Nimbus\TwoFactor\WebauthnCredentialKindMigration;

/** A migrated database with the two-factor tables, removed by drop(). */
final class TwoFactorTestDatabase
{
    public readonly ArcanoDatabaseProvider $databases;

    private readonly ArcanoMigrationManager $migrations;

    private function __construct(private readonly string $directory)
    {
        mkdir($directory . '/migrations', 0o777, true);
        $this->databases = new ArcanoDatabaseProvider(ArcanoTestDatabase::config($directory . '/two-factor.sqlite'));
        $this->migrations = new ArcanoMigrationManager($this->databases, $directory . '/migrations');
    }

    /**
     * @param bool $authTables Also the tables of the core auth services (`refresh_tokens`, ...).
     * @param bool $credentialKind Also `webauthn_credentials.kind` (0.8.5); false: the 0.8 schema.
     * @param bool $lockCount Also `two_factor_credentials.lock_count` (0.8.8); false: the 0.8.7 schema.
     */
    public static function create(bool $authTables = false, bool $credentialKind = true, bool $lockCount = true): self
    {
        $database = new self(sys_get_temp_dir() . '/nimbus-2fa-' . bin2hex(random_bytes(6)));
        if ($authTables) {
            $database->migrations->publish('create_auth_tables', AuthTablesMigration::class);
        }
        $database->migrations->publish('create_two_factor_tables', TwoFactorTablesMigration::class);
        $database->migrations->migrate();
        if ($credentialKind) {
            $database->migrateCredentialKind();
        }
        if ($lockCount) {
            $database->migrateLockCount();
        }
        return $database;
    }

    /** Upgrades a 0.8.7 schema as an application does: publish and run the 0.8.8 migration. */
    public function migrateLockCount(): void
    {
        $this->migrations->publish('add_two_factor_lock_count', TwoFactorLockCountMigration::class);
        $this->migrations->migrate();
    }

    /** Upgrades a 0.8 schema as an application does: publish and run the 0.8.5 migration. */
    public function migrateCredentialKind(): void
    {
        $this->migrations->publish('add_webauthn_credential_kind', WebauthnCredentialKindMigration::class);
        $this->migrations->migrate();
    }

    /** Rolls back the last migration, as `migrate:rollback` does: the 0.8.5 one in a database created without `$lockCount`. */
    public function rollbackCredentialKind(): void
    {
        $this->migrations->rollback();
    }

    public function drop(): void
    {
        $this->migrations->rollback();
        $this->databases->releaseCurrent();
        $this->databases->disconnectIdle();
        foreach (glob($this->directory . '/migrations/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->directory . '/migrations');
        @unlink($this->directory . '/two-factor.sqlite');
        @rmdir($this->directory);
    }
}
