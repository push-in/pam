<?php

declare(strict_types=1);

namespace Nimbus\Tests\Integrity;

use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoMigrationManager;
use Nimbus\Integrity\AppAttestKeysMigration;
use Nimbus\Tests\Database\ArcanoTestDatabase;

/** A database with `app_attest_keys` migrated as an application does, removed by drop(). */
final class IntegrityTestDatabase
{
    public readonly ArcanoDatabaseProvider $databases;

    private readonly ArcanoMigrationManager $migrations;

    private function __construct(private readonly string $directory)
    {
        mkdir($directory . '/migrations', 0o777, true);
        $this->databases = new ArcanoDatabaseProvider(ArcanoTestDatabase::config($directory . '/integrity.sqlite'));
        $this->migrations = new ArcanoMigrationManager($this->databases, $directory . '/migrations');
    }

    public static function create(): self
    {
        $database = new self(sys_get_temp_dir() . '/nimbus-integrity-' . bin2hex(random_bytes(6)));
        $database->migrations->publish('create_app_attest_keys', AppAttestKeysMigration::class);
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
        @unlink($this->directory . '/integrity.sqlite');
        @rmdir($this->directory);
    }
}
