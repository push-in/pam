<?php

declare(strict_types=1);

namespace Nimbus\Tests\Database;

use Arcano\ORM\Mapper\Mapper;
use Arcano\ORM\ORM;
use Arcano\ORM\Schema;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Database\ArcanoTenantMapper;
use Nimbus\Database\ArcanoTenantScope;
use Nimbus\Tenancy\ArcanoTenancy;
use Nimbus\Tenancy\Tenant;
use Nimbus\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ArcanoTenancy::class)]
#[CoversClass(ArcanoTenantMapper::class)]
#[CoversClass(ArcanoTenantScope::class)]
final class ArcanoTenancyTest extends TestCase
{
    private static ?string $path = null;

    protected function setUp(): void
    {
        if (!class_exists(ORM::class)) {
            self::markTestSkipped('pushinbr/arcano is not installed.');
        }
        // A file database outlives the connections each request releases.
        self::$path = tempnam(sys_get_temp_dir(), 'arcano') ?: null;
    }

    protected function tearDown(): void
    {
        if (self::$path !== null) {
            @unlink(self::$path);
            self::$path = null;
        }
    }

    public function testTenantRolesAreStampedAndIsolated(): void
    {
        [$manager, , $container] = self::environment();
        ArcanoTenancy::protect($manager, 'arcano_record');

        $container->beginScope();
        $container->scopedInstance(TenantContext::class, new TenantContext(new TestTenant('tenant-a')));
        $record = new TenantRecord();
        $record->title = 'A';
        $manager->entityManager()->persist($record)->run();
        self::assertSame('tenant-a', $record->tenant_id);
        self::assertSame(['A'], self::titles($manager));
        $container->endScope();
        $manager->releaseCurrentRequest();

        $container->beginScope();
        $container->scopedInstance(TenantContext::class, new TenantContext(new TestTenant('tenant-b')));
        $record = new TenantRecord();
        $record->title = 'B';
        $manager->entityManager()->persist($record)->run();
        self::assertSame(['B'], self::titles($manager));
        self::assertNull($manager->repository(TenantRecord::class)->findByPK(1));
        $container->endScope();
        $manager->releaseCurrentRequest();
    }

    public function testTenantRolesFailClosedWithoutTenantContext(): void
    {
        [$manager] = self::environment();
        ArcanoTenancy::protect($manager, TenantRecord::class);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('active TenantContext');
        $manager->repository(TenantRecord::class)->findAll();
    }

    public function testTenantRolesRejectCrossTenantAssignment(): void
    {
        [$manager, , $container] = self::environment();
        ArcanoTenancy::protect($manager, TenantRecord::class);
        $container->beginScope();
        $container->scopedInstance(TenantContext::class, new TenantContext(new TestTenant('tenant-a')));
        $record = new TenantRecord();
        $record->title = 'Invalid';
        $record->tenant_id = 'tenant-b';

        try {
            $this->expectException(\LogicException::class);
            $manager->entityManager()->persist($record)->run();
        } finally {
            $container->endScope();
        }
    }

    /** @return list<string> */
    private static function titles(ArcanoManager $manager): array
    {
        $titles = [];
        foreach ($manager->repository(TenantRecord::class)->findAll() as $record) {
            self::assertInstanceOf(TenantRecord::class, $record);
            $titles[] = $record->title;
        }
        sort($titles);
        return $titles;
    }

    /** @return array{ArcanoManager, null, Container} */
    private static function environment(): array
    {
        $driver = ArcanoTestDatabase::driver();
        $databases = new ArcanoDatabaseProvider(ArcanoTestDatabase::config(self::$path ?? ':memory:'));
        $container = new Container();
        $manager = new ArcanoManager($databases, [
            TenantRecord::class => [
                Schema::ROLE => 'arcano_record',
                Schema::MAPPER => Mapper::class,
                Schema::DATABASE => 'default',
                Schema::TABLE => 'arcano_tenant_records',
                Schema::PRIMARY_KEY => 'id',
                Schema::COLUMNS => ['id', 'tenant_id', 'title'],
                Schema::TYPECAST => ['id' => 'int'],
                Schema::SCHEMA => [],
                Schema::RELATIONS => [],
            ],
        ], $container);
        $id = match ($driver) {
            'mysql' => 'INT AUTO_INCREMENT PRIMARY KEY',
            'pgsql' => 'SERIAL PRIMARY KEY',
            'sqlsrv' => 'INT IDENTITY(1,1) PRIMARY KEY',
            default => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        };
        $text = match ($driver) {
            'mysql' => 'VARCHAR(255)',
            'sqlsrv' => 'NVARCHAR(255)',
            default => 'TEXT',
        };
        $database = $manager->database();
        $database->execute('DROP TABLE IF EXISTS arcano_tenant_records');
        $database->execute("CREATE TABLE arcano_tenant_records (id {$id}, tenant_id {$text} NOT NULL, title {$text} NOT NULL)");
        return [$manager, null, $container];
    }
}

class TenantRecord
{
    public ?int $id = null;

    public ?string $tenant_id = null;

    public string $title = '';
}

final readonly class TestTenant implements Tenant
{
    public function __construct(private string $id)
    {
    }

    public function identifier(): string
    {
        return $this->id;
    }
}
