<?php

declare(strict_types=1);

namespace Nimbus\Tests\TwoFactor;

use Nimbus\Auth\AuthTablesMigration;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoMigrationManager;
use Nimbus\Tests\Database\ArcanoTestDatabase;
use Nimbus\TwoFactor\TwoFactorTablesMigration;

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

    /** @param bool $authTables Also the tables of the core auth services (`refresh_tokens`, ...). */
    public static function create(bool $authTables = false): self
    {
        $database = new self(sys_get_temp_dir() . '/nimbus-2fa-' . bin2hex(random_bytes(6)));
        if ($authTables) {
            $database->migrations->publish('create_auth_tables', AuthTablesMigration::class);
        }
        $database->migrations->publish('create_two_factor_tables', TwoFactorTablesMigration::class);
        $database->migrations->migrate();
        return $database;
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
