<?php

declare(strict_types=1);

namespace Nimbus\Tests\Runtime;

use Arcano\ORM\Mapper\Mapper;
use Arcano\ORM\ORM;
use Arcano\ORM\Schema;
use Nimbus\App;
use Nimbus\Database\ArcanoManager;
use Nimbus\Database\ArcanoServiceProvider;
use Nimbus\Jobs\JobOutcome;
use Nimbus\Jobs\JobWorker;
use Nimbus\Jobs\MemoryJobDispatcher;
use Nimbus\Runtime\Background;
use Nimbus\Tests\Database\ArcanoTestDatabase;
use Nimbus\Tests\Jobs\ReportJob;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Jobs end like requests: ArcanoServiceProvider empties Arcano's identity map after every
 * job, so an entity loaded by one job is never handed to the next (push-in/pam-team#1097).
 */
#[CoversClass(Background::class)]
#[CoversClass(ArcanoServiceProvider::class)]
#[CoversClass(JobWorker::class)]
final class BackgroundArcanoTest extends TestCase
{
    private const string TOKEN = '0123456789abcdef0123456789abcdef';

    private ?string $path = null;

    protected function setUp(): void
    {
        if (!class_exists(ORM::class)) {
            self::markTestSkipped('pushinbr/arcano is not installed.');
        }
        // A file database outlives the connections each job releases.
        $this->path = tempnam(sys_get_temp_dir(), 'nimbus-background') ?: null;
    }

    protected function tearDown(): void
    {
        putenv('PAM_TASK_WORKER');
        putenv('PAM_TASK_TOKEN');
        if ($this->path !== null) {
            @unlink($this->path);
            $this->path = null;
        }
    }

    public function testStandaloneJobsStartWithAnEmptyIdentityMap(): void
    {
        [$app, $seen] = $this->application();

        $app->background()->run(intervalSeconds: 0.001, maximumTicks: 1);

        self::assertJobsSawTheirOwnEntities($seen);
    }

    public function testTaskWorkerJobsStartWithAnEmptyIdentityMap(): void
    {
        [$app, $seen] = $this->application();
        putenv('PAM_TASK_WORKER=1');
        putenv('PAM_TASK_TOKEN=' . self::TOKEN);

        $tick = new Request('POST', '/', [], ['x-pam-task' => ['tick'], 'x-pam-task-token' => [self::TOKEN]], '');
        self::assertSame(204, $app->handle($tick, new Response())->export()['status']);

        self::assertJobsSawTheirOwnEntities($seen);
    }

    /** @param \ArrayObject<int, BackgroundNote> $seen */
    private static function assertJobsSawTheirOwnEntities(\ArrayObject $seen): void
    {
        $notes = $seen->getArrayCopy();
        self::assertCount(2, $notes, 'Both jobs ran in the tick.');
        [$first, $second] = $notes;
        self::assertSame('first', $first->title);
        self::assertSame('first', $second->title);
        self::assertNotSame($first, $second, 'The second job got the entity the first job loaded.');
    }

    /** @return array{App, \ArrayObject<int, BackgroundNote>} */
    private function application(): array
    {
        $app = new App(discoverPackages: false);
        $app->provider(new ArcanoServiceProvider(ArcanoTestDatabase::config($this->path ?? ':memory:'), [
            BackgroundNote::class => [
                Schema::ROLE => 'background_note',
                Schema::MAPPER => Mapper::class,
                Schema::DATABASE => 'default',
                Schema::TABLE => 'nimbus_background_notes',
                Schema::PRIMARY_KEY => 'id',
                Schema::COLUMNS => ['id', 'title'],
                Schema::TYPECAST => ['id' => 'int'],
                Schema::SCHEMA => [],
                Schema::RELATIONS => [],
            ],
        ]));
        $app->boot();
        $arcano = $app->container()->get(ArcanoManager::class);
        self::assertInstanceOf(ArcanoManager::class, $arcano);
        $database = $arcano->database();
        $id = match (ArcanoTestDatabase::driver()) {
            'mysql' => 'INT AUTO_INCREMENT PRIMARY KEY',
            'pgsql' => 'SERIAL PRIMARY KEY',
            'sqlsrv' => 'INT IDENTITY(1,1) PRIMARY KEY',
            default => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        };
        $text = ArcanoTestDatabase::driver() === 'sqlsrv' ? 'NVARCHAR(255)' : 'VARCHAR(255)';
        $database->execute('DROP TABLE IF EXISTS nimbus_background_notes');
        $database->execute("CREATE TABLE nimbus_background_notes (id {$id}, title {$text} NOT NULL)");
        $database->insert('nimbus_background_notes')->values(['title' => 'first'])->run();
        $noteId = $database->query('SELECT id FROM nimbus_background_notes')->fetchColumn();
        self::assertTrue(is_int($noteId) || is_string($noteId));
        $noteId = (int) $noteId;
        $arcano->releaseCurrentRequest();

        $queue = new MemoryJobDispatcher();
        $queue->dispatch(new ReportJob(1));
        $queue->dispatch(new ReportJob(2));
        /** @var \ArrayObject<int, BackgroundNote> $seen */
        $seen = new \ArrayObject();
        $app->background()->queue(new JobWorker($queue, static function (object $job) use ($arcano, $noteId, $seen): JobOutcome {
            $note = $arcano->repository(BackgroundNote::class)->findByPK($noteId);
            self::assertInstanceOf(BackgroundNote::class, $note);
            $seen[] = $note;
            return JobOutcome::Complete;
        }));
        return [$app, $seen];
    }
}

class BackgroundNote
{
    public ?int $id = null;

    public string $title = '';
}
