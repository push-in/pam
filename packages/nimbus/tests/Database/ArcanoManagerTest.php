<?php

declare(strict_types=1);

namespace Nimbus\Tests\Database;

use Arcano\ORM\Mapper\Mapper;
use Arcano\ORM\ORM;
use Arcano\ORM\Schema;
use Arcano\ORM\Select\QueryBuilder;
use Arcano\ORM\Select\ScopeInterface;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Database\ArcanoQueryLogger;
use Nimbus\Database\DatabaseHealthCheck;
use Nimbus\Database\QueryBudget;
use Nimbus\Database\QueryBudgetViolation;
use Nimbus\Database\QueryMonitor;
use Nimbus\Health\HealthState;
use Nimbus\Http\JsonResource;
use Nimbus\Pagination\Paginator;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ArcanoDatabaseProvider::class)]
#[CoversClass(ArcanoManager::class)]
#[CoversClass(ArcanoQueryLogger::class)]
#[CoversClass(QueryMonitor::class)]
#[CoversClass(Paginator::class)]
final class ArcanoManagerTest extends TestCase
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

    public function testItPersistsAndReadsEntitiesInTransactions(): void
    {
        [$manager] = self::environment();

        $user = $manager->transaction(static function () use ($manager): ArcanoUser {
            $user = new ArcanoUser();
            $user->email = 'dev@example.com';
            $manager->entityManager()->persist($user)->run();
            return $user;
        });

        self::assertInstanceOf(ArcanoUser::class, $user);
        self::assertSame(1, $user->id);
        self::assertSame($user, $manager->repository(ArcanoUser::class)->findByPK(1));
        $manager->releaseCurrentRequest();

        $reloaded = $manager->repository('arcano_user')->findOne(['email' => 'dev@example.com']);
        self::assertInstanceOf(ArcanoUser::class, $reloaded);
        self::assertNotSame($user, $reloaded);
    }

    public function testItPaginatesByPageAndByCursor(): void
    {
        [$manager] = self::environment();
        for ($i = 1; $i <= 45; ++$i) {
            $manager->database()->execute('INSERT INTO arcano_users (email) VALUES (?)', ["user{$i}@example.com"]);
        }
        $request = static fn (array $query): Request => new Request('GET', '/users', $query, [], '');

        $page = Paginator::paginate($manager->select(ArcanoUser::class), $request(['page' => '3']));
        self::assertCount(5, $page->items);
        self::assertSame(['current_page' => 3, 'per_page' => 20, 'last_page' => 3, 'total' => 45], $page->meta);
        self::assertSame('/users?page=2', $page->links['prev']);
        self::assertNull($page->links['next']);

        $ids = [];
        $cursor = null;
        do {
            $page = Paginator::cursor($manager->select(ArcanoUser::class), $request(
                ['per_page' => '20'] + ($cursor === null ? [] : ['cursor' => $cursor]),
            ));
            foreach ($page->items as $user) {
                self::assertInstanceOf(ArcanoUser::class, $user);
                $ids[] = $user->id;
            }
            $cursor = $page->meta['next_cursor'];
        } while (is_string($cursor));
        self::assertSame(range(1, 45), $ids);

        $body = PaginatedUser::collection(Paginator::paginate($manager->select(ArcanoUser::class), $request(['per_page' => '2'])))
            ->toResponse($request([]), new Response())->export()['body'];
        $json = json_decode((string) $body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertIsArray($json['meta']);
        self::assertIsArray($json['links']);
        self::assertSame([['email' => 'user1@example.com'], ['email' => 'user2@example.com']], $json['data']);
        self::assertSame(23, $json['meta']['last_page']);
        self::assertSame('/users?per_page=2&page=2', $json['links']['next']);
    }

    public function testReleasingARequestRollsBackItsOpenTransaction(): void
    {
        [$manager] = self::environment();
        $manager->database()->begin();
        $manager->database()->insert('arcano_users')->values(['email' => 'lost@example.com'])->run();
        $manager->releaseCurrentRequest();

        $count = $manager->database()->query('SELECT COUNT(*) FROM arcano_users')->fetchColumn();
        self::assertTrue(is_int($count) || is_string($count));
        self::assertSame(0, (int) $count);
        $manager->releaseCurrentRequest();
    }

    public function testConcurrentFibersReceiveIndependentConnectionsAndIdentityMaps(): void
    {
        [$manager] = self::environment();
        $operation = static function () use ($manager): void {
            $orm = $manager->orm();
            $database = $manager->database();
            \Fiber::suspend([$orm, $database]);
            self::assertSame($orm, $manager->orm());
            self::assertSame($database, $manager->database());
            $manager->releaseCurrentRequest();
        };

        $first = new \Fiber($operation);
        $second = new \Fiber($operation);
        $firstState = $first->start();
        $secondState = $second->start();
        self::assertIsArray($firstState);
        self::assertIsArray($secondState);
        [$firstOrm, $firstDatabase] = $firstState;
        [$secondOrm, $secondDatabase] = $secondState;
        self::assertInstanceOf(ORM::class, $firstOrm);
        self::assertInstanceOf(ORM::class, $secondOrm);

        self::assertNotSame($firstOrm, $secondOrm);
        self::assertNotSame($firstOrm->getHeap(), $secondOrm->getHeap());
        self::assertNotSame($firstDatabase, $secondDatabase);
        $first->resume();
        $second->resume();
        $manager->releaseCurrentRequest();
    }

    public function testDatabaseHealthCheckReportsConnectivity(): void
    {
        [$manager] = self::environment();
        $result = (new DatabaseHealthCheck($manager))->check();

        self::assertSame(HealthState::Healthy, $result->state);
        self::assertArrayHasKey('latency_ms', $result->details);
        $manager->releaseCurrentRequest();
    }

    public function testQueryBudgetsDetectRepeatedQueries(): void
    {
        [$manager, $monitor] = self::environment();
        $monitor->begin(new QueryBudget(
            maximumQueries: 2,
            maximumElapsedMilliseconds: 1_000,
            maximumDuplicateQueries: 1,
        ));

        $manager->repository(ArcanoUser::class)->findByPK(7);
        $manager->orm()->getHeap()->clean();
        $manager->repository(ArcanoUser::class)->findByPK(7);
        $report = $monitor->finish();

        self::assertSame(2, $report->count);
        self::assertSame([QueryBudgetViolation::DuplicateQuery], $report->violations);
        self::assertSame([2], array_values($report->duplicates));
        $manager->releaseCurrentRequest();
    }

    public function testQueryBudgetsAreFiberLocal(): void
    {
        [$manager, $monitor] = self::environment();
        $operation = static function () use ($manager, $monitor): void {
            $monitor->begin(new QueryBudget());
            $manager->database()->query('SELECT 1')->close();
            \Fiber::suspend();
            self::assertSame(1, $monitor->finish()->count);
            $manager->releaseCurrentRequest();
        };

        $first = new \Fiber($operation);
        $second = new \Fiber($operation);
        $first->start();
        $second->start();
        $first->resume();
        $second->resume();
        $manager->releaseCurrentRequest();
    }


    public function testRoleScopesFilterEverySelect(): void
    {
        [$manager] = self::environment();
        foreach (['A', 'B'] as $title) {
            $record = new ArcanoRecord();
            $record->tenant_id = 't';
            $record->title = $title;
            $manager->entityManager()->persist($record)->run();
        }
        $manager->releaseCurrentRequest();

        $manager->scopeRole('arcano_record', new ArcanoTitleScope('B'));

        self::assertSame(['B'], self::titles($manager->repository(ArcanoRecord::class)->findAll()));
        // select() is the query API of the docs: the role scope applies there too, by class and
        // by role, whatever the query shape (record A has id 1).
        foreach ([ArcanoRecord::class, 'arcano_record'] as $role) {
            self::assertSame(['B'], self::titles($manager->select($role)->fetchAll()));
            self::assertSame(['B'], self::titles($manager->select($role)->orderBy('id')->limit(5)->fetchAll()));
            self::assertNull($manager->select($role)->wherePK(1)->fetchOne());
            self::assertNull($manager->select($role)->where('title', 'A')->fetchOne());
            self::assertSame(1, $manager->select($role)->count());
        }
        $request = new Request('GET', '/records', [], [], '');
        self::assertSame(1, Paginator::paginate($manager->select(ArcanoRecord::class), $request)->meta['total']);
        self::assertSame(['B'], self::titles(Paginator::cursor($manager->select(ArcanoRecord::class), $request)->items));
        // updateOrCreate() (and firstOrCreate()) look up through select(): the row outside the
        // scope is neither returned nor updated.
        $updated = $manager->updateOrCreate(ArcanoRecord::class, ['title' => 'A'], ['tenant_id' => 'u']);
        self::assertInstanceOf(ArcanoRecord::class, $updated);
        self::assertNotSame(1, $updated->id);
        $rows = $manager->database()->query('SELECT tenant_id FROM arcano_records WHERE id = 1')->fetchAll();
        self::assertSame('t', $rows[0]['tenant_id'] ?? null);
        $manager->releaseCurrentRequest();
    }

    public function testRoleScopesCheckTheRoleAndTheMapper(): void
    {
        [$manager, , $container] = self::environment();
        self::assertSame($container, $manager->container());

        try {
            $manager->scopeRole('missing', new ArcanoTitleScope('A'));
            self::fail('Unknown roles are rejected.');
        } catch (\InvalidArgumentException) {
        }
        $manager->scopeRole(ArcanoRecord::class, new ArcanoTitleScope('A'), ArcanoTitleMapper::class);
        $this->expectException(\LogicException::class);
        $manager->scopeRole(ArcanoRecord::class, new ArcanoTitleScope('A'), ArcanoOtherMapper::class);
    }

    /**
     * @param iterable<mixed> $records
     * @return list<string>
     */
    private static function titles(iterable $records): array
    {
        $titles = [];
        foreach ($records as $record) {
            self::assertInstanceOf(ArcanoRecord::class, $record);
            $titles[] = $record->title;
        }
        sort($titles);
        return $titles;
    }

    /** @return array{ArcanoManager, QueryMonitor, Container} */
    private static function environment(): array
    {
        $driver = ArcanoTestDatabase::driver();
        $databases = new ArcanoDatabaseProvider(ArcanoTestDatabase::config(self::$path ?? ':memory:'));
        $monitor = QueryMonitor::forArcano($databases);
        $container = new Container();
        $manager = new ArcanoManager($databases, self::schema(), $container);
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
        $database->execute('DROP TABLE IF EXISTS arcano_users');
        $database->execute('DROP TABLE IF EXISTS arcano_records');
        $database->execute("CREATE TABLE arcano_users (id {$id}, email {$text} NOT NULL)");
        $database->execute("CREATE TABLE arcano_records (id {$id}, tenant_id {$text} NOT NULL, title {$text} NOT NULL)");
        return [$manager, $monitor, $container];
    }

    /** @return array<class-string, array<int, mixed>> */
    private static function schema(): array
    {
        return [
            ArcanoUser::class => [
                Schema::ROLE => 'arcano_user',
                Schema::MAPPER => Mapper::class,
                Schema::DATABASE => 'default',
                Schema::TABLE => 'arcano_users',
                Schema::PRIMARY_KEY => 'id',
                Schema::COLUMNS => ['id', 'email'],
                Schema::TYPECAST => ['id' => 'int'],
                Schema::SCHEMA => [],
                Schema::RELATIONS => [],
            ],
            ArcanoRecord::class => [
                Schema::ROLE => 'arcano_record',
                Schema::MAPPER => Mapper::class,
                Schema::DATABASE => 'default',
                Schema::TABLE => 'arcano_records',
                Schema::PRIMARY_KEY => 'id',
                Schema::COLUMNS => ['id', 'tenant_id', 'title'],
                Schema::TYPECAST => ['id' => 'int'],
                Schema::SCHEMA => [],
                Schema::RELATIONS => [],
            ],
        ];
    }
}

class ArcanoUser
{
    public ?int $id = null;

    public string $email = '';
}

class ArcanoRecord
{
    public ?int $id = null;

    public ?string $tenant_id = null;

    public string $title = '';
}

final readonly class ArcanoTitleScope implements ScopeInterface
{
    public function __construct(private string $title)
    {
    }

    public function apply(QueryBuilder $query): void
    {
        $query->where('title', $this->title);
    }
}

class ArcanoTitleMapper extends Mapper
{
}

class ArcanoOtherMapper extends Mapper
{
}

final readonly class PaginatedUser extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->resource;
        \assert($user instanceof ArcanoUser);
        return ['email' => $user->email];
    }
}
