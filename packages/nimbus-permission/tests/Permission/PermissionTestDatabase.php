<?php

declare(strict_types=1);

namespace Nimbus\Tests\Permission;

use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoMigrationManager;
use Nimbus\Permission\PermissionTablesMigration;
use Nimbus\Tests\Database\ArcanoTestDatabase;

/** A migrated database with the permission tables, removed by drop(). */
final class PermissionTestDatabase
{
    public readonly ArcanoDatabaseProvider $databases;

    private readonly ArcanoMigrationManager $migrations;

    private function __construct(private readonly string $directory)
    {
        mkdir($directory . '/migrations', 0o777, true);
        $this->databases = new ArcanoDatabaseProvider(ArcanoTestDatabase::config($directory . '/permission.sqlite'));
        $this->migrations = new ArcanoMigrationManager($this->databases, $directory . '/migrations');
    }

    public static function create(): self
    {
        $database = new self(sys_get_temp_dir() . '/nimbus-permission-' . bin2hex(random_bytes(6)));
        $database->migrations->publish('create_permission_tables', PermissionTablesMigration::class);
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
        @unlink($this->directory . '/permission.sqlite');
        @rmdir($this->directory);
    }
}
