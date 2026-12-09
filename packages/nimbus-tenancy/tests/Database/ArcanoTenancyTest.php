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
        self::assertSame(['A'], self::titles($manager->repository(TenantRecord::class)->findAll()));
        $container->endScope();
        $manager->releaseCurrentRequest();

        $container->beginScope();
        $container->scopedInstance(TenantContext::class, new TenantContext(new TestTenant('tenant-b')));
        $record = new TenantRecord();
        $record->title = 'B';
        $manager->entityManager()->persist($record)->run();
        self::assertSame(['B'], self::titles($manager->repository(TenantRecord::class)->findAll()));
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

    public function testSelectIsLimitedToTheCurrentTenant(): void
    {
        [$manager, , $container] = self::environment();
        ArcanoTenancy::protect($manager, TenantRecord::class);
        $ids = self::seed($manager, $container, ['tenant-a' => 'A', 'tenant-b' => 'B']);

        self::inTenant($container, 'tenant-a', static function () use ($manager, $ids): void {
            foreach ([TenantRecord::class, 'arcano_record'] as $role) {
                self::assertSame(['A'], self::titles($manager->select($role)->fetchAll()));
                self::assertSame(['A'], self::titles($manager->select($role)->orderBy('id')->limit(10)->fetchAll()));
                self::assertNull($manager->select($role)->wherePK($ids['tenant-b'])->fetchOne());
                self::assertNull($manager->select($role)->where('title', 'B')->fetchOne());
                self::assertSame(1, $manager->select($role)->count());
            }
            // firstOrCreate() looks up through select(): another tenant's row is not returned.
            $record = $manager->firstOrCreate(TenantRecord::class, ['title' => 'B']);
            self::assertInstanceOf(TenantRecord::class, $record);
            self::assertNotSame($ids['tenant-b'], $record->id);
            self::assertSame('tenant-a', $record->tenant_id);
        });
        $manager->releaseCurrentRequest();
        self::assertSame([['tenant-a', 'A'], ['tenant-b', 'B'], ['tenant-a', 'B']], self::rows($manager, 'arcano_tenant_records'));
    }

    public function testSelectsAndWritesFailClosedWithoutTenantContext(): void
    {
        [$manager, , $container] = self::environment();
        ArcanoTenancy::protect($manager, TenantRecord::class);
        $id = self::seed($manager, $container, ['tenant-a' => 'A'])['tenant-a'];
        $record = self::inTenant($container, 'tenant-a', static fn (): ?object => $manager->select(TenantRecord::class)->wherePK($id)->fetchOne());
        self::assertInstanceOf(TenantRecord::class, $record);

        $operations = [
            'select()->fetchAll()' => static fn (): mixed => $manager->select(TenantRecord::class)->fetchAll(),
            'select()->wherePK()->fetchOne()' => static fn (): mixed => $manager->select(TenantRecord::class)->wherePK($id)->fetchOne(),
            'select()->count()' => static fn (): mixed => $manager->select(TenantRecord::class)->count(),
            'update' => static function () use ($manager, $record): void {
                $record->title = 'changed without a tenant';
                $manager->entityManager()->persist($record)->run();
            },
            'delete' => static fn (): mixed => $manager->entityManager()->delete($record)->run(),
        ];
        foreach ($operations as $name => $operation) {
            try {
                $operation();
                self::fail("{$name} ran without a TenantContext.");
            } catch (\LogicException $error) {
                self::assertStringContainsString('active TenantContext', $error->getMessage(), $name);
            }
        }
        $manager->releaseCurrentRequest();
        self::assertSame([['tenant-a', 'A']], self::rows($manager, 'arcano_tenant_records'));
    }

    public function testAnEntityCannotMoveToAnotherTenant(): void
    {
        [$manager, , $container] = self::environment();
        ArcanoTenancy::protect($manager, TenantRecord::class);
        $id = self::seed($manager, $container, ['tenant-a' => 'A'])['tenant-a'];

        self::inTenant($container, 'tenant-a', static function () use ($manager, $id): void {
            $record = $manager->select(TenantRecord::class)->wherePK($id)->fetchOne();
            self::assertInstanceOf(TenantRecord::class, $record);
            $record->tenant_id = 'tenant-b';
            self::assertLogicException('moved to another tenant', static fn (): mixed => $manager->entityManager()->persist($record)->run());
        });
        $manager->releaseCurrentRequest();
        self::assertSame([['tenant-a', 'A']], self::rows($manager, 'arcano_tenant_records'));
    }

    public function testAnotherTenantsEntityCannotBeUpdatedOrDeleted(): void
    {
        [$manager, , $container] = self::environment();
        ArcanoTenancy::protect($manager, TenantRecord::class);
        $ids = self::seed($manager, $container, ['tenant-a' => 'A', 'tenant-b' => 'B']);

        // A job that switches tenants keeps the entities it loaded under the previous one.
        $record = self::inTenant($container, 'tenant-b', static fn (): ?object => $manager->select(TenantRecord::class)->wherePK($ids['tenant-b'])->fetchOne());
        self::assertInstanceOf(TenantRecord::class, $record);
        self::inTenant($container, 'tenant-a', static function () use ($manager, $record): void {
            $record->title = 'changed under tenant-a';
            self::assertLogicException('of another tenant', static fn (): mixed => $manager->entityManager()->persist($record)->run());
            self::assertLogicException('of another tenant', static fn (): mixed => $manager->entityManager()->delete($record)->run());
        });
        $manager->releaseCurrentRequest();
        self::assertSame([['tenant-a', 'A'], ['tenant-b', 'B']], self::rows($manager, 'arcano_tenant_records'));
    }

    public function testUpdatesAndDeletesStayInsideTheTenant(): void
    {
        [$manager, , $container] = self::environment();
        ArcanoTenancy::protect($manager, TenantRecord::class);

        self::inTenant($container, 'tenant-a', static function () use ($manager): void {
            $record = new TenantRecord();
            $record->title = 'A';
            $manager->entityManager()->persist($record)->run();
            $record->title = 'A2';
            $manager->entityManager()->persist($record)->run();
            $gone = new TenantRecord();
            $gone->title = 'gone';
            $manager->entityManager()->persist($gone)->run();
            $manager->entityManager()->delete($gone)->run();
        });
        $manager->releaseCurrentRequest();
        self::assertSame([['tenant-a', 'A2']], self::rows($manager, 'arcano_tenant_records'));

        // The UPDATE and the DELETE carry the tenant: a row that left the tenant after the load is not touched.
        self::inTenant($container, 'tenant-a', static function () use ($manager): void {
            $record = $manager->select(TenantRecord::class)->fetchOne();
            self::assertInstanceOf(TenantRecord::class, $record);
            $manager->database()->execute("UPDATE arcano_tenant_records SET tenant_id = 'tenant-b'");
            $record->title = 'A3';
            $manager->entityManager()->persist($record)->run();
            $manager->entityManager()->delete($record)->run();
        });
        $manager->releaseCurrentRequest();
        self::assertSame([['tenant-b', 'A2']], self::rows($manager, 'arcano_tenant_records'));
    }

    public function testCamelCaseTenantFieldsAreStampedAndChecked(): void
    {
        [$manager, , $container] = self::environment();
        ArcanoTenancy::protect($manager, CamelTenantRecord::class);

        self::inTenant($container, 'tenant-a', static function () use ($manager): void {
            $record = new CamelTenantRecord();
            $record->title = 'A';
            $manager->entityManager()->persist($record)->run();
            self::assertSame('tenant-a', $record->tenantId);

            $intruder = new CamelTenantRecord();
            $intruder->title = 'X';
            $intruder->tenantId = 'tenant-b';
            self::assertLogicException('assigned to another tenant', static fn (): mixed => $manager->entityManager()->persist($intruder)->run());

            $record->tenantId = 'tenant-b';
            self::assertLogicException('moved to another tenant', static fn (): mixed => $manager->entityManager()->persist($record)->run());
        });
        $manager->releaseCurrentRequest();
        self::inTenant($container, 'tenant-b', static function () use ($manager): void {
            self::assertSame([], self::titles($manager->select(CamelTenantRecord::class)->fetchAll()));
        });
        $manager->releaseCurrentRequest();
        self::assertSame([['tenant-a', 'A']], self::rows($manager, 'arcano_tenant_camel_records'));
    }

    public function testTheTenantColumnMayBeNamedByItsField(): void
    {
        [$manager, , $container] = self::environment();
        ArcanoTenancy::protect($manager, CamelTenantRecord::class, 'tenantId');

        self::inTenant($container, 'tenant-a', static function () use ($manager): void {
            $record = new CamelTenantRecord();
            $record->title = 'A';
            $manager->entityManager()->persist($record)->run();
            self::assertSame(['A'], self::titles($manager->select(CamelTenantRecord::class)->fetchAll()));
        });
        $manager->releaseCurrentRequest();
        self::inTenant($container, 'tenant-b', static function () use ($manager): void {
            self::assertSame([], self::titles($manager->select(CamelTenantRecord::class)->fetchAll()));
        });
        $manager->releaseCurrentRequest();
        self::assertSame([['tenant-a', 'A']], self::rows($manager, 'arcano_tenant_camel_records'));
    }

    public function testAnUnmappedTenantColumnFailsClosed(): void
    {
        [$manager, , $container] = self::environment();
        ArcanoTenancy::protect($manager, TenantRecord::class, 'company_id');

        self::inTenant($container, 'tenant-a', static function () use ($manager): void {
            $record = new TenantRecord();
            $record->title = 'A';
            self::assertLogicException('company_id is not a column of arcano_record', static fn (): mixed => $manager->entityManager()->persist($record)->run());
        });
        $manager->releaseCurrentRequest();
        self::assertSame([], self::rows($manager, 'arcano_tenant_records'));
    }

    /**
     * @param iterable<mixed> $records
     * @return list<string>
     */
    private static function titles(iterable $records): array
    {
        $titles = [];
        foreach ($records as $record) {
            self::assertTrue($record instanceof TenantRecord || $record instanceof CamelTenantRecord);
            $titles[] = $record->title;
        }
        sort($titles);
        return $titles;
    }

    /**
     * Runs `$operation` in a container scope of the tenant, as a request or a job does.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private static function inTenant(Container $container, string $tenant, callable $operation): mixed
    {
        $container->beginScope();
        $container->scopedInstance(TenantContext::class, new TenantContext(new TestTenant($tenant)));
        try {
            return $operation();
        } finally {
            $container->endScope();
        }
    }

    /**
     * One TenantRecord per tenant, each written in its own request.
     *
     * @param array<string, string> $titles title by tenant
     * @return array<string, int> id by tenant
     */
    private static function seed(ArcanoManager $manager, Container $container, array $titles): array
    {
        $ids = [];
        foreach ($titles as $tenant => $title) {
            $ids[$tenant] = self::inTenant($container, $tenant, static function () use ($manager, $title): int {
                $record = new TenantRecord();
                $record->title = $title;
                $manager->entityManager()->persist($record)->run();
                self::assertIsInt($record->id);
                return $record->id;
            });
            $manager->releaseCurrentRequest();
        }
        return $ids;
    }

    /** @return list<array{mixed, mixed}> tenant column and title of every row of `$table`, by id */
    private static function rows(ArcanoManager $manager, string $table): array
    {
        $rows = [];
        foreach ($manager->database()->query("SELECT tenant_id, title FROM {$table} ORDER BY id")->fetchAll() as $row) {
            self::assertIsArray($row);
            $rows[] = [$row['tenant_id'] ?? null, $row['title'] ?? null];
        }
        return $rows;
    }

    private static function assertLogicException(string $message, callable $operation): void
    {
        try {
            $operation();
        } catch (\LogicException $error) {
            self::assertStringContainsString($message, $error->getMessage());
            return;
        }
        self::fail("Expected a LogicException with \"{$message}\".");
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
            CamelTenantRecord::class => [
                Schema::ROLE => 'arcano_camel_record',
                Schema::MAPPER => Mapper::class,
                Schema::DATABASE => 'default',
                Schema::TABLE => 'arcano_tenant_camel_records',
                Schema::PRIMARY_KEY => 'id',
                // #[Column(name: 'tenant_id')] public ?string $tenantId
                Schema::COLUMNS => ['id' => 'id', 'tenantId' => 'tenant_id', 'title' => 'title'],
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
        // Nullable, as in applications that add the tenant column to an existing table.
        $database->execute('DROP TABLE IF EXISTS arcano_tenant_camel_records');
        $database->execute("CREATE TABLE arcano_tenant_camel_records (id {$id}, tenant_id {$text} NULL, title {$text} NOT NULL)");
        return [$manager, null, $container];
    }
}

class TenantRecord
{
    public ?int $id = null;

    public ?string $tenant_id = null;

    public string $title = '';
}

class CamelTenantRecord
{
    public ?int $id = null;

    public ?string $tenantId = null;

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
