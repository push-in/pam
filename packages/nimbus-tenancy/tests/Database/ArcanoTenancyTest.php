<?php

declare(strict_types=1);

namespace Nimbus\Tests\Database;

use Arcano\ORM\Mapper\Mapper;
use Arcano\ORM\ORM;
use Arcano\ORM\Relation;
use Arcano\ORM\Schema;
use Arcano\ORM\Select\QueryScope;
use Nimbus\App;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Database\ArcanoTenantMapper;
use Nimbus\Database\ArcanoTenantScope;
use Nimbus\Jobs\JobOutcome;
use Nimbus\Jobs\JobWorker;
use Nimbus\Jobs\MemoryJobDispatcher;
use Nimbus\Runtime\Background;
use Nimbus\Tenancy\ArcanoTenancy;
use Nimbus\Tenancy\Tenant;
use Nimbus\Tenancy\TenantContext;
use Nimbus\Tests\Jobs\ReportJob;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresMethod;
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

    /**
     * A worker running jobs of several tenants: the job of tenant A loads its order, then
     * the job of tenant B resolves the lazy order of an invoice whose order_id points at
     * A's order (accepted by an unscoped `exists:orders,id`). The relation must not come
     * from the identity map left by A's job.
     */
    public function testRunKeepsALazyRelationFromResolvingAnotherTenantsEntity(): void
    {
        [$manager] = self::environment();
        [$orderId, $invoiceId] = self::crossTenantInvoice($manager);

        $loaded = ArcanoTenancy::run($manager, new TestTenant('tenant-a'), static function () use ($manager, $orderId): ?string {
            $order = $manager->repository(TenantRecord::class)->findByPK($orderId);
            return $order instanceof TenantRecord ? $order->title : null;
        });
        self::assertSame('A-SECRET', $loaded);

        $leaked = ArcanoTenancy::run($manager, new TestTenant('tenant-b'), static function () use ($manager, $invoiceId): mixed {
            $invoice = $manager->repository(TenantInvoice::class)->findByPK($invoiceId);
            self::assertInstanceOf(TenantInvoice::class, $invoice);
            self::assertSame('B', $invoice->title);
            return $invoice->order;
        });
        self::assertNull($leaked);
    }

    /**
     * An older job of tenant A opened the scope by hand and left A's order in the identity
     * map; the run() of tenant B that follows on the same worker must not resolve B's lazy
     * relation from it. Reported by the security review of push-in/pam#456.
     */
    public function testRunIgnoresTheIdentityMapLeftByAManualScope(): void
    {
        [$manager, , $container] = self::environment();
        [$orderId, $invoiceId] = self::crossTenantInvoice($manager);

        $order = self::inTenant($container, 'tenant-a', static fn (): ?object => $manager->repository(TenantRecord::class)->findByPK($orderId));
        self::assertInstanceOf(TenantRecord::class, $order);

        $leaked = ArcanoTenancy::run($manager, new TestTenant('tenant-b'), static function () use ($manager, $invoiceId): mixed {
            $invoice = $manager->repository(TenantInvoice::class)->findByPK($invoiceId);
            self::assertInstanceOf(TenantInvoice::class, $invoice);
            return $invoice->order;
        });
        self::assertNull($leaked, 'leaked '.($leaked instanceof TenantRecord ? $leaked->title : get_debug_type($leaked)));
    }

    /**
     * The path the queue docs recommend: `pam start --task-workers`, whose tick App::handle()
     * answers. Two jobs of different tenants in the same tick both run, each inside its
     * run(), and B's lazy relation does not resolve to A's order (push-in/pam-team#1097:
     * the tick ran inside the request scope and every run() threw). Needs pushinbr/nimbus
     * 0.8.22; the lowest-versions job skips it until the constraint is raised.
     */
    #[RequiresMethod(Background::class, 'handles')]
    public function testJobsOfTwoTenantsRunInTheSameTaskWorkerTick(): void
    {
        $app = new App(discoverPackages: false);
        [$manager] = self::environment($app->container());
        [$orderId, $invoiceId] = self::crossTenantInvoice($manager);
        $queue = new MemoryJobDispatcher();
        $queue->dispatch(new ReportJob(1));
        $queue->dispatch(new ReportJob(2));
        $failures = [];
        $seen = new \ArrayObject();
        $app->background()->queue(new JobWorker($queue, static function (object $job) use ($manager, $orderId, $invoiceId, $seen, &$failures): JobOutcome {
            self::assertInstanceOf(ReportJob::class, $job);
            try {
                $seen[] = $job->reportId === 1
                    ? ArcanoTenancy::run($manager, new TestTenant('tenant-a'), static function () use ($manager, $orderId): array {
                        $order = $manager->repository(TenantRecord::class)->findByPK($orderId);
                        return ['a', $order instanceof TenantRecord ? $order->title : null, count($manager->repository(TenantInvoice::class)->findAll())];
                    })
                    : ArcanoTenancy::run($manager, new TestTenant('tenant-b'), static function () use ($manager, $invoiceId): array {
                        $invoice = $manager->repository(TenantInvoice::class)->findByPK($invoiceId);
                        self::assertInstanceOf(TenantInvoice::class, $invoice);
                        return ['b', $invoice->title, $invoice->order?->title];
                    });
            } catch (\Throwable $error) {
                $failures[] = $error::class . ': ' . $error->getMessage();
                throw $error;
            }
            return JobOutcome::Complete;
        }));
        putenv('PAM_TASK_WORKER=1');
        putenv('PAM_TASK_TOKEN=0123456789abcdef0123456789abcdef');
        try {
            $tick = new Request('POST', '/', [], [
                'x-pam-task' => ['tick'],
                'x-pam-task-token' => ['0123456789abcdef0123456789abcdef'],
            ], '');
            self::assertSame(204, $app->handle($tick, new Response())->export()['status']);
        } finally {
            putenv('PAM_TASK_WORKER');
            putenv('PAM_TASK_TOKEN');
        }

        self::assertSame([], $failures);
        self::assertSame([['a', 'A-SECRET', 0], ['b', 'B', null]], $seen->getArrayCopy());
        self::assertSame([], $queue->pending());
    }

    /** The same jobs with only beginScope()/endScope(): the map of A's job answers B's relation. */
    public function testScopeWithoutRunLeaksTheIdentityMapAcrossTenants(): void
    {
        [$manager, , $container] = self::environment();
        [$orderId, $invoiceId] = self::crossTenantInvoice($manager);

        self::inTenant($container, 'tenant-a', static fn (): ?object => $manager->repository(TenantRecord::class)->findByPK($orderId));
        $leaked = self::inTenant($container, 'tenant-b', static function () use ($manager, $invoiceId): mixed {
            $invoice = $manager->repository(TenantInvoice::class)->findByPK($invoiceId);
            self::assertInstanceOf(TenantInvoice::class, $invoice);
            return $invoice->order;
        });
        // Documents why jobs use run(): if this starts returning null, the ORM resolves
        // lazy references with the scope and run() only needs the scope handling.
        self::assertInstanceOf(TenantRecord::class, $leaked);
        self::assertSame('A-SECRET', $leaked->title);
    }

    public function testRunScopesTheTenantAndReturnsTheResult(): void
    {
        [$manager, , $container] = self::environment();
        ArcanoTenancy::protect($manager, TenantRecord::class);
        $tenant = new TestTenant('tenant-a');

        $result = ArcanoTenancy::run($manager, $tenant, static function (Tenant $given) use ($manager, $container, $tenant): string {
            self::assertSame($tenant, $given);
            self::assertSame($tenant, $container->get(Tenant::class));
            $context = $container->get(TenantContext::class);
            self::assertInstanceOf(TenantContext::class, $context);
            self::assertSame($tenant, $context->tenant);
            $record = new TenantRecord();
            $record->title = 'A';
            $manager->entityManager()->persist($record)->run();
            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame([['tenant-a', 'A']], self::rows($manager, 'arcano_tenant_records'));
        // The scope is gone: protected roles fail closed again.
        self::assertLogicException('active TenantContext', static fn (): mixed => $manager->repository(TenantRecord::class)->findAll());
        // And the next run can open its own.
        self::assertSame(['A'], ArcanoTenancy::run($manager, $tenant, static fn (): array => self::titles($manager->repository(TenantRecord::class)->findAll())));
    }

    public function testRunEndsTheScopeAndEmptiesTheIdentityMapWhenTheWorkThrows(): void
    {
        [$manager, , $container] = self::environment();
        [$orderId, $invoiceId] = self::crossTenantInvoice($manager);

        try {
            ArcanoTenancy::run($manager, new TestTenant('tenant-a'), static function () use ($manager, $orderId): never {
                self::assertInstanceOf(TenantRecord::class, $manager->repository(TenantRecord::class)->findByPK($orderId));
                throw new \RuntimeException('job failed');
            });
            self::fail('The failure of the work must reach the caller.');
        } catch (\RuntimeException $failure) {
            self::assertSame('job failed', $failure->getMessage());
        }

        self::assertLogicException('active TenantContext', static fn (): mixed => $manager->repository(TenantRecord::class)->findAll());
        // A manual scope does not empty the map, so this only passes if run() emptied it on the way out.
        self::assertNull(self::inTenant($container, 'tenant-b', static function () use ($manager, $invoiceId): mixed {
            $invoice = $manager->repository(TenantInvoice::class)->findByPK($invoiceId);
            self::assertInstanceOf(TenantInvoice::class, $invoice);
            return $invoice->order;
        }));
    }

    /**
     * run() also empties the map on the way out: a job of tenant B that still opens the
     * scope by hand, after a run() of tenant A on the same worker, finds nothing of A there.
     */
    public function testRunLeavesNothingInTheIdentityMapForAManualScopeAfterIt(): void
    {
        [$manager, , $container] = self::environment();
        [$orderId, $invoiceId] = self::crossTenantInvoice($manager);

        ArcanoTenancy::run($manager, new TestTenant('tenant-a'), static function () use ($manager, $orderId): void {
            self::assertInstanceOf(TenantRecord::class, $manager->repository(TenantRecord::class)->findByPK($orderId));
        });
        self::assertNull(self::inTenant($container, 'tenant-b', static function () use ($manager, $invoiceId): mixed {
            $invoice = $manager->repository(TenantInvoice::class)->findByPK($invoiceId);
            self::assertInstanceOf(TenantInvoice::class, $invoice);
            return $invoice->order;
        }));
    }

    public function testRunInsideAnActiveScopeFailsAndLeavesItUntouched(): void
    {
        [$manager, , $container] = self::environment();
        [$orderId] = self::crossTenantInvoice($manager);

        self::inTenant($container, 'tenant-a', function () use ($manager, $container, $orderId): void {
            $order = $manager->repository(TenantRecord::class)->findByPK($orderId);
            self::assertInstanceOf(TenantRecord::class, $order);
            try {
                ArcanoTenancy::run($manager, new TestTenant('tenant-b'), static fn (): never => self::fail('The work must not run.'));
                self::fail('A run inside an active scope must fail.');
            } catch (\LogicException $error) {
                self::assertStringContainsString('already active', $error->getMessage());
            }
            // The request's scope and identity map are the caller's: still there.
            $context = $container->get(TenantContext::class);
            self::assertInstanceOf(TenantContext::class, $context);
            self::assertSame('tenant-a', $context->tenant->identifier());
            self::assertSame($order, $manager->orm()->getHeap()->find('arcano_record', ['id' => $orderId]));
        });
    }

    public function testRunKeepsATransactionOpenedOutsideIt(): void
    {
        [$manager] = self::environment();
        ArcanoTenancy::protect($manager, TenantRecord::class);
        $database = $manager->database();

        $database->begin();
        ArcanoTenancy::run($manager, new TestTenant('tenant-a'), static function () use ($manager): void {
            $record = new TenantRecord();
            $record->title = 'A';
            $manager->entityManager()->persist($record)->run();
        });
        self::assertSame(1, $database->getDriver()->getTransactionLevel());
        $database->commit();

        self::assertSame([['tenant-a', 'A']], self::rows($manager, 'arcano_tenant_records'));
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

    /**
     * Protects both roles and writes A's order and B's invoice pointing at it, as an
     * unscoped `exists:orders,id` rule lets B do.
     *
     * @return array{int, int} the order id and the invoice id
     */
    private static function crossTenantInvoice(ArcanoManager $manager): array
    {
        ArcanoTenancy::protect($manager, TenantRecord::class);
        ArcanoTenancy::protect($manager, TenantInvoice::class);
        $database = $manager->database();
        $database->insert('arcano_tenant_records')->values(['tenant_id' => 'tenant-a', 'title' => 'A-SECRET'])->run();
        $orderId = (int) $database->query('SELECT id FROM arcano_tenant_records WHERE title = ?', ['A-SECRET'])->fetchColumn();
        $database->insert('arcano_tenant_invoices')->values(['tenant_id' => 'tenant-b', 'order_id' => $orderId, 'title' => 'B'])->run();
        $invoiceId = (int) $database->query('SELECT id FROM arcano_tenant_invoices WHERE title = ?', ['B'])->fetchColumn();
        $manager->releaseCurrentRequest();
        self::assertGreaterThan(0, $orderId);
        self::assertGreaterThan(0, $invoiceId);
        return [$orderId, $invoiceId];
    }

    public function testQueryScopesAddToTheTenantScope(): void
    {
        [$manager, , $container] = self::environment();
        [, $invoiceId] = self::crossTenantInvoice($manager);
        $out = self::inTenant($container, 'tenant-b', static function () use ($manager, $invoiceId): array {
            $records = $manager->repository(TenantRecord::class);
            $invoices = $manager->repository(TenantInvoice::class);
            return [
                'own scope' => self::titles($records->select()->scope(new QueryScope(['title' => 'A-SECRET']))->fetchAll()),
                'scope removed' => self::titles($records->select()->scope()->fetchAll()),
                'load scope false' => $invoices->select()->load('order', ['scope' => false])->wherePK($invoiceId)->fetchOne()?->order,
                'load own scope' => $invoices->select()->load('order', ['scope' => new QueryScope([])])->wherePK($invoiceId)->fetchOne()?->order,
            ];
        });

        self::assertSame(['own scope' => [], 'scope removed' => [], 'load scope false' => null, 'load own scope' => null], $out);
    }

    public function testSoftDeleteScopeAndTenantScopeBothApply(): void
    {
        [$manager, , $container] = self::environment();
        ArcanoTenancy::protect($manager, TenantRecord::class);
        $database = $manager->database();
        foreach ([['tenant-a', 'A-LIVE'], ['tenant-b', 'B-LIVE'], ['tenant-b', 'B-DELETED']] as [$tenant, $title]) {
            $database->insert('arcano_tenant_records')->values(['tenant_id' => $tenant, 'title' => $title])->run();
        }
        $manager->releaseCurrentRequest();

        $titles = self::inTenant($container, 'tenant-b', static fn (): array => self::titles(
            $manager->repository(TenantRecord::class)->select()
                ->scope(new QueryScope(['title' => ['!=' => 'B-DELETED']]))
                ->fetchAll(),
        ));

        self::assertSame(['B-LIVE'], $titles);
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
    private static function environment(?Container $container = null): array
    {
        $driver = ArcanoTestDatabase::driver();
        $databases = new ArcanoDatabaseProvider(ArcanoTestDatabase::config(self::$path ?? ':memory:'));
        $container ??= new Container();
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
            TenantInvoice::class => [
                Schema::ROLE => 'arcano_invoice',
                Schema::MAPPER => Mapper::class,
                Schema::DATABASE => 'default',
                Schema::TABLE => 'arcano_tenant_invoices',
                Schema::PRIMARY_KEY => 'id',
                Schema::COLUMNS => ['id', 'tenant_id', 'order_id', 'title'],
                Schema::TYPECAST => ['id' => 'int', 'order_id' => 'int'],
                Schema::SCHEMA => [],
                Schema::RELATIONS => [
                    // Lazy, the default load of a belongsTo.
                    'order' => [
                        Relation::TYPE => Relation::BELONGS_TO,
                        Relation::TARGET => 'arcano_record',
                        Relation::LOAD => Relation::LOAD_PROMISE,
                        Relation::SCHEMA => [
                            Relation::CASCADE => true,
                            Relation::NULLABLE => true,
                            Relation::INNER_KEY => 'order_id',
                            Relation::OUTER_KEY => 'id',
                        ],
                    ],
                ],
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
        $database->execute('DROP TABLE IF EXISTS arcano_tenant_invoices');
        $database->execute("CREATE TABLE arcano_tenant_invoices (id {$id}, tenant_id {$text} NOT NULL, order_id INTEGER NULL, title {$text} NOT NULL)");
        return [$manager, null, $container];
    }
}

class TenantRecord
{
    public ?int $id = null;

    public ?string $tenant_id = null;

    public string $title = '';
}

class TenantInvoice
{
    public ?int $id = null;

    public ?string $tenant_id = null;

    public ?int $order_id = null;

    public string $title = '';

    public ?TenantRecord $order = null;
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
