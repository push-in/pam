<?php

declare(strict_types=1);

namespace Nimbus\Tests\Tenancy;

use Arcano\ORM\Mapper\Mapper;
use Arcano\ORM\ORM;
use Arcano\ORM\Schema;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Jobs\DatabaseJobQueue;
use Nimbus\Jobs\InvokableJobHandler;
use Nimbus\Jobs\JobCodec;
use Nimbus\Jobs\JobOutcome;
use Nimbus\Jobs\JobRunResult;
use Nimbus\Jobs\JobWorker;
use Nimbus\Jobs\MemoryJobDispatcher;
use Nimbus\Jobs\SerializableJob;
use Nimbus\Tenancy\ArcanoTenancy;
use Nimbus\Tenancy\Tenant;
use Nimbus\Tenancy\TenantContext;
use Nimbus\Tenancy\TenantJob;
use Nimbus\Tenancy\TenantJobDispatcher;
use Nimbus\Tenancy\TenantJobHandler;
use Nimbus\Tenancy\TenantNotFoundException;
use Nimbus\Tenancy\TenantRepository;
use Nimbus\Tests\Database\ArcanoTestDatabase;
use Nimbus\Tests\Jobs\QueueDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TenantJob::class)]
#[CoversClass(TenantJobDispatcher::class)]
#[CoversClass(TenantJobHandler::class)]
#[CoversClass(TenantNotFoundException::class)]
final class TenantJobsTest extends TestCase
{
    private ?string $path = null;

    private ?QueueDatabase $queueDatabase = null;

    protected function setUp(): void
    {
        if (!class_exists(ORM::class)) {
            self::markTestSkipped('pushinbr/arcano is not installed.');
        }
        $this->path = tempnam(sys_get_temp_dir(), 'tenant-jobs') ?: null;
    }

    protected function tearDown(): void
    {
        $this->queueDatabase?->drop();
        $this->queueDatabase = null;
        if ($this->path !== null) {
            @unlink($this->path);
            $this->path = null;
        }
    }

    /** Jobs of A and B, alternated on the same worker: each reads only its tenant's rows. */
    public function testEachJobRunsInTheTenantItWasDispatchedIn(): void
    {
        [$manager, $container] = $this->environment();
        $queue = new MemoryJobDispatcher();
        $jobs = new TenantJobDispatcher($queue, $container);
        foreach ([['tenant-a', 1], ['tenant-b', 2], ['tenant-a', 3], ['tenant-b', 4]] as [$tenant, $id]) {
            self::inTenant($container, $tenant, static fn () => $jobs->dispatch(new NoteTitlesJob($id)));
        }
        $seen = new \ArrayObject();
        $worker = new JobWorker($queue, new TenantJobHandler(self::reader($manager, $seen), self::tenants(), $manager));

        self::assertSame(4, $worker->work());

        self::assertSame([
            [1, 'tenant-a', ['A1', 'A2']],
            [2, 'tenant-b', ['B1']],
            [3, 'tenant-a', ['A1', 'A2']],
            [4, 'tenant-b', ['B1']],
        ], $seen->getArrayCopy());
        self::assertSame([], $queue->pending());
        self::assertNull($container->scopedValue(TenantContext::class));
    }

    /**
     * The database queue stores the wrapper as JSON; a worker in another process, with its
     * own codec, decodes it and still runs each job in its tenant.
     */
    public function testAPersistentQueueCarriesTheTenantToAnotherProcess(): void
    {
        [$manager, $container] = $this->environment();
        $this->queueDatabase = QueueDatabase::create();
        $codec = new JobCodec([NoteTitlesJob::class, TenantJob::class]);
        $jobs = new TenantJobDispatcher(new DatabaseJobQueue($this->queueDatabase->databases, $codec), $container, $codec);
        self::inTenant($container, 'tenant-b', static fn () => $jobs->dispatch(new NoteTitlesJob(7)));
        self::inTenant($container, 'tenant-a', static fn () => $jobs->dispatch(new NoteTitlesJob(8)));

        $payloads = $this->queueDatabase->databases->database()->query('SELECT payload FROM jobs ORDER BY created_at, id')->fetchAll();
        self::assertCount(2, $payloads);
        foreach ($payloads as $row) {
            self::assertIsArray($row);
            self::assertIsString($row['payload']);
            self::assertStringStartsWith('{"schema":1,"name":"nimbus.tenant-job","payload":{"tenant":"tenant-', $row['payload']);
            self::assertStringContainsString('"name":"notes.titles"', $row['payload']);
        }

        $workerCodec = new JobCodec([TenantJob::class, NoteTitlesJob::class]);
        $queue = new DatabaseJobQueue($this->queueDatabase->databases, $workerCodec);
        $seen = new \ArrayObject();
        $worker = new JobWorker($queue, new TenantJobHandler(self::reader($manager, $seen), self::tenants(), $manager, $workerCodec));

        self::assertSame(2, $worker->work());
        $runs = $seen->getArrayCopy();
        usort($runs, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        self::assertSame([[7, 'tenant-b', ['B1']], [8, 'tenant-a', ['A1', 'A2']]], $runs);
        self::assertSame(0, $queue->size());
    }

    /**
     * The wiring of the docs: InvokableJobHandler under TenantJobHandler, so the job's
     * handle() gets the Tenant and the ArcanoManager injected inside its tenant.
     */
    public function testAnInvokableJobGetsItsTenantInjected(): void
    {
        [$manager, $container] = $this->environment();
        $container->instance(ArcanoManager::class, $manager);
        $queue = new MemoryJobDispatcher();
        $jobs = new TenantJobDispatcher($queue, $container);
        self::inTenant($container, 'tenant-b', static fn () => $jobs->dispatch(new CountNotesJob()));
        self::inTenant($container, 'tenant-a', static fn () => $jobs->dispatch(new CountNotesJob()));
        CountNotesJob::$counted = [];

        $worker = new JobWorker($queue, new TenantJobHandler(new InvokableJobHandler($container), self::tenants(), $manager));

        self::assertSame(2, $worker->work());
        self::assertSame([['tenant-b', 1], ['tenant-a', 2]], CountNotesJob::$counted);
    }

    public function testAJobWhoseTenantIsGoneFailsWithoutRunning(): void
    {
        [$manager, $container] = $this->environment();
        $queue = new MemoryJobDispatcher();
        $jobs = new TenantJobDispatcher($queue, $container);
        self::inTenant($container, 'tenant-gone', static fn () => $jobs->dispatch(new NoteTitlesJob(1), maximumAttempts: 2));
        $ran = 0;
        $handler = new TenantJobHandler(static function () use (&$ran): JobOutcome {
            ++$ran;
            return JobOutcome::Complete;
        }, self::tenants(), $manager);

        self::assertSame(JobRunResult::Retried, (new JobWorker($queue, $handler, retryDelaySeconds: 0))->runOne());
        self::assertSame(JobRunResult::DeadLettered, (new JobWorker($queue, $handler))->runOne(time() + 1));
        self::assertSame(0, $ran);
        self::assertCount(1, $queue->deadLetters());

        $this->expectException(TenantNotFoundException::class);
        $handler->handle(TenantJob::wrap('tenant-gone', new NoteTitlesJob(2)));
    }

    /**
     * The model of the docs: identifier() is the primary key and the resolvers' repository
     * looks up the subdomain. Tenant 42 registered the subdomain "7", the id of tenant 7: the
     * repository hands a job of tenant 7 to tenant 42, and the handler must refuse it.
     */
    public function testATenantFoundUnderAnotherKeyNeverRunsTheJob(): void
    {
        $container = new Container();
        $companies = self::companies();
        $queue = new MemoryJobDispatcher();
        $jobs = new TenantJobDispatcher($queue, $container);
        self::inTenantOf($container, $companies->findByIdentifier('victim'), static fn () => $jobs->dispatch(new NoteTitlesJob(1), maximumAttempts: 1));
        $ran = [];
        $handler = new TenantJobHandler(static function () use ($container, &$ran): JobOutcome {
            $ran[] = $container->get(Tenant::class);
            return JobOutcome::Complete;
        }, $companies, $container);

        self::assertSame(JobRunResult::DeadLettered, (new JobWorker($queue, $handler))->runOne());
        self::assertSame([], $ran);
        self::assertNull($container->scopedValue(TenantContext::class));

        $this->expectException(TenantNotFoundException::class);
        $this->expectExceptionMessage('another identifier()');
        $handler->handle(TenantJob::wrap('7', new NoteTitlesJob(2)));
    }

    /** With a finder by identifier(), the same job runs in tenant 7, its own. */
    public function testAFinderByIdentifierRunsTheJobInItsTenant(): void
    {
        $container = new Container();
        $companies = self::companies();
        $queue = new MemoryJobDispatcher();
        $jobs = new TenantJobDispatcher($queue, $container);
        self::inTenantOf($container, $companies->findByIdentifier('victim'), static fn () => $jobs->dispatch(new NoteTitlesJob(1)));
        self::inTenantOf($container, $companies->findByIdentifier('7'), static fn () => $jobs->dispatch(new NoteTitlesJob(2)));
        $ran = [];
        $handler = new TenantJobHandler(static function (object $job) use ($container, &$ran): JobOutcome {
            self::assertInstanceOf(NoteTitlesJob::class, $job);
            $tenant = $container->get(Tenant::class);
            self::assertInstanceOf(JobCompany::class, $tenant);
            $ran[] = [$job->id, $tenant->id, $tenant->subdomain];
            return JobOutcome::Complete;
        }, $companies->findById(...), $container);

        self::assertSame(2, (new JobWorker($queue, $handler))->work());
        self::assertSame([[1, 7, 'victim'], [2, 42, '7']], $ran);
        self::assertSame([], $queue->deadLetters());
    }

    public function testAJobDispatchedOutsideATenantRunsAsBefore(): void
    {
        [$manager, $container] = $this->environment();
        $queue = new MemoryJobDispatcher();
        $job = new NoteTitlesJob(5);

        $envelope = (new TenantJobDispatcher($queue, $container))->dispatch($job);

        self::assertSame($job, $envelope->job);
        $seen = [];
        $handler = new TenantJobHandler(static function (object $given) use ($container, &$seen): JobOutcome {
            $seen[] = [$given, $container->scopedValue(TenantContext::class)];
            return JobOutcome::Complete;
        }, self::tenants(), $manager);
        self::assertSame(JobRunResult::Completed, (new JobWorker($queue, $handler))->runOne());
        self::assertSame([[$job, null]], $seen);
    }

    /** An explicit TenantJob (a job for another tenant) is dispatched as it is, never wrapped twice. */
    public function testAnExplicitTenantJobIsNotWrappedAgain(): void
    {
        [, $container] = $this->environment();
        $queue = new MemoryJobDispatcher();
        $explicit = TenantJob::wrap('tenant-b', new NoteTitlesJob(1));

        $envelope = self::inTenant($container, 'tenant-a', static fn () => (new TenantJobDispatcher($queue, $container))->dispatch($explicit));

        self::assertSame($explicit, $envelope->job);
    }

    /** Without Arcano, the handler opens a container scope of the tenant and always ends it. */
    public function testWithAContainerTheJobRunsInAScopeOfItsTenant(): void
    {
        $container = new Container();
        $seen = [];
        $handler = new TenantJobHandler(static function (object $job) use ($container, &$seen): JobOutcome {
            $tenant = $container->get(Tenant::class);
            $context = $container->scopedValue(TenantContext::class);
            self::assertInstanceOf(Tenant::class, $tenant);
            self::assertInstanceOf(TenantContext::class, $context);
            self::assertSame($tenant, $context->tenant);
            $seen[] = $tenant->identifier();
            if ($job instanceof NoteTitlesJob && $job->id === 2) {
                throw new \RuntimeException('job failed');
            }
            return JobOutcome::Retry;
        }, self::tenants(), $container);

        self::assertSame(JobOutcome::Retry, $handler->handle(TenantJob::wrap('tenant-b', new NoteTitlesJob(1))));
        self::assertNull($container->scopedValue(TenantContext::class));
        try {
            $handler->handle(TenantJob::wrap('tenant-a', new NoteTitlesJob(2)));
            self::fail('The job failure must reach the worker.');
        } catch (\RuntimeException $error) {
            self::assertSame('job failed', $error->getMessage());
        }
        self::assertNull($container->scopedValue(TenantContext::class));
        self::assertSame(['tenant-b', 'tenant-a'], $seen);
    }

    public function testTheWrapperRoundTripsThroughTheCodec(): void
    {
        $codec = new JobCodec([TenantJob::class, NoteTitlesJob::class]);

        $decoded = $codec->decode($codec->encode(TenantJob::wrap('tenant-a', new NoteTitlesJob(9), $codec)));

        self::assertInstanceOf(TenantJob::class, $decoded);
        self::assertSame('tenant-a', $decoded->tenant);
        $job = $decoded->job($codec);
        self::assertInstanceOf(NoteTitlesJob::class, $job);
        self::assertSame(9, $job->id);
        // Re-encoding a job read back keeps its envelope (a retried or re-dispatched job).
        self::assertSame($codec->encode($decoded), $codec->encode(TenantJob::wrap('tenant-a', new NoteTitlesJob(9), $codec)));
    }

    public function testTheCarriedJobMustBeRegisteredInTheCodec(): void
    {
        $codec = new JobCodec([TenantJob::class]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not registered');
        $codec->encode(TenantJob::wrap('tenant-a', new NoteTitlesJob(1), $codec));
    }

    public function testAPersistentQueueNeedsTheCodecAndASerializableJob(): void
    {
        $codec = new JobCodec([TenantJob::class, NoteTitlesJob::class]);
        foreach ([TenantJob::wrap('tenant-a', new NoteTitlesJob(1)), TenantJob::wrap('tenant-a', new \stdClass(), $codec)] as $job) {
            try {
                $codec->encode($job);
                self::fail('Encoding must fail.');
            } catch (\LogicException $error) {
                self::assertStringContainsString('JobCodec given to TenantJobDispatcher', $error->getMessage());
            }
        }
        $decoded = $codec->decode($codec->encode(TenantJob::wrap('tenant-a', new NoteTitlesJob(1), $codec)));
        self::assertInstanceOf(TenantJob::class, $decoded);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('needs the JobCodec of that queue');
        $decoded->job();
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPayloads')]
    public function testAnInvalidPayloadIsRefused(array $payload): void
    {
        $this->expectException(\UnexpectedValueException::class);
        TenantJob::fromJobPayload($payload);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidPayloads(): iterable
    {
        $job = ['schema' => 1, 'name' => 'notes.titles', 'payload' => ['id' => 1]];
        yield 'empty' => [[]];
        yield 'no tenant' => [['job' => $job]];
        yield 'empty tenant' => [['tenant' => '', 'job' => $job]];
        yield 'integer tenant' => [['tenant' => 7, 'job' => $job]];
        yield 'job as string' => [['tenant' => 'a', 'job' => '{"schema":1}']];
        yield 'extra key' => [['tenant' => 'a', 'job' => $job, 'class' => 'X']];
        yield 'keys reordered' => [['job' => $job, 'tenant' => 'a']];
    }

    public function testWrapRefusesAnEmptyTenantAndANestedWrapper(): void
    {
        foreach (['' => new NoteTitlesJob(1), 'tenant-a' => TenantJob::wrap('tenant-b', new NoteTitlesJob(1))] as $tenant => $job) {
            try {
                TenantJob::wrap((string) $tenant, $job);
                self::fail('Wrapping must fail.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** The inner handler of the tests: records the job, the tenant and the titles it can read. */
    private static function reader(ArcanoManager $manager, \ArrayObject $seen): \Closure
    {
        return static function (object $job) use ($manager, $seen): JobOutcome {
            self::assertInstanceOf(NoteTitlesJob::class, $job);
            $context = $manager->container()?->scopedValue(TenantContext::class);
            self::assertInstanceOf(TenantContext::class, $context);
            $titles = [];
            foreach ($manager->repository(TenantNote::class)->findAll() as $note) {
                self::assertInstanceOf(TenantNote::class, $note);
                $titles[] = $note->title;
            }
            sort($titles);
            $seen[] = [$job->id, $context->tenant->identifier(), $titles];
            return JobOutcome::Complete;
        };
    }

    private static function tenants(): TenantRepository
    {
        return new class implements TenantRepository {
            public function findByIdentifier(string $identifier): ?Tenant
            {
                return in_array($identifier, ['tenant-a', 'tenant-b'], true) ? new JobTenant($identifier) : null;
            }
        };
    }

    /**
     * The repository of the docs: findByIdentifier() looks up the subdomain, while
     * identifier() is the primary key. Tenant 42 chose the subdomain "7".
     */
    private static function companies(): JobCompanies
    {
        return new JobCompanies([new JobCompany(7, 'victim'), new JobCompany(42, '7')]);
    }

    /**
     * @template T
     * @param \Closure(): T $operation
     * @return T
     */
    private static function inTenantOf(Container $container, ?Tenant $tenant, \Closure $operation): mixed
    {
        self::assertNotNull($tenant);
        $container->beginScope();
        $container->scopedInstance(TenantContext::class, new TenantContext($tenant));
        try {
            return $operation();
        } finally {
            $container->endScope();
        }
    }

    /**
     * @template T
     * @param \Closure(): T $operation
     * @return T
     */
    private static function inTenant(Container $container, string $tenant, \Closure $operation): mixed
    {
        $container->beginScope();
        $container->scopedInstance(TenantContext::class, new TenantContext(new JobTenant($tenant)));
        try {
            return $operation();
        } finally {
            $container->endScope();
        }
    }

    /** @return array{ArcanoManager, Container} */
    private function environment(): array
    {
        $driver = ArcanoTestDatabase::driver();
        $container = new Container();
        $manager = new ArcanoManager(new ArcanoDatabaseProvider(ArcanoTestDatabase::config($this->path ?? ':memory:')), [
            TenantNote::class => [
                Schema::ROLE => 'tenant_note',
                Schema::MAPPER => Mapper::class,
                Schema::DATABASE => 'default',
                Schema::TABLE => 'tenant_job_notes',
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
        $database->execute('DROP TABLE IF EXISTS tenant_job_notes');
        $database->execute("CREATE TABLE tenant_job_notes (id {$id}, tenant_id {$text} NOT NULL, title {$text} NOT NULL)");
        foreach ([['tenant-a', 'A1'], ['tenant-b', 'B1'], ['tenant-a', 'A2']] as [$tenant, $title]) {
            $database->insert('tenant_job_notes')->values(['tenant_id' => $tenant, 'title' => $title])->run();
        }
        $manager->releaseCurrentRequest();
        ArcanoTenancy::protect($manager, TenantNote::class);
        return [$manager, $container];
    }
}

class TenantNote
{
    public ?int $id = null;

    public ?string $tenant_id = null;

    public string $title = '';
}

final readonly class NoteTitlesJob implements SerializableJob
{
    public function __construct(public int $id)
    {
    }

    public static function jobName(): string
    {
        return 'notes.titles';
    }

    public function toJobPayload(): array
    {
        return ['id' => $this->id];
    }

    public static function fromJobPayload(array $payload): self
    {
        $id = $payload['id'] ?? null;
        if (!is_int($id)) {
            throw new \UnexpectedValueException('Note titles job payload is invalid.');
        }
        return new self($id);
    }
}

final class CountNotesJob
{
    /** @var list<array{string, int}> */
    public static array $counted = [];

    public function handle(Tenant $tenant, ArcanoManager $arcano): void
    {
        self::$counted[] = [$tenant->identifier(), count($arcano->repository(TenantNote::class)->findAll())];
    }
}

final readonly class JobTenant implements Tenant
{
    public function __construct(private string $id)
    {
    }

    public function identifier(): string
    {
        return $this->id;
    }
}

final readonly class JobCompany implements Tenant
{
    public function __construct(public int $id, public string $subdomain)
    {
    }

    public function identifier(): string
    {
        return (string) $this->id;
    }
}

final readonly class JobCompanies implements TenantRepository
{
    /** @param list<JobCompany> $rows */
    public function __construct(private array $rows)
    {
    }

    public function findByIdentifier(string $identifier): ?Tenant
    {
        foreach ($this->rows as $company) {
            if ($company->subdomain === $identifier) {
                return $company;
            }
        }
        return null;
    }

    public function findById(string $id): ?Tenant
    {
        foreach ($this->rows as $company) {
            if ((string) $company->id === $id) {
                return $company;
            }
        }
        return null;
    }
}
