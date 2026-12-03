<?php

declare(strict_types=1);

namespace Nimbus\Tests\Audit;

use Arcano\ORM\Mapper\Mapper;
use Arcano\ORM\Schema;
use Nimbus\App;
use Nimbus\Audit\Auditable;
use Nimbus\Audit\AuditLog;
use Nimbus\Audit\AuditObserver;
use Nimbus\Audit\AuditServiceProvider;
use Nimbus\Audit\AuditTablesMigration;
use Nimbus\Audit\PendingActivity;
use Nimbus\Auth\AuthContext;
use Nimbus\Auth\TokenPrincipal;
use Nimbus\Console\Kernel;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Database\ArcanoMigrationManager;
use Nimbus\Tests\Database\ArcanoTestDatabase;
use Pam\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function Nimbus\Audit\activity;

#[CoversClass(AuditLog::class)]
#[CoversClass(AuditObserver::class)]
#[CoversClass(AuditServiceProvider::class)]
#[CoversClass(PendingActivity::class)]
final class AuditLogTest extends TestCase
{
    private string $directory;

    private ArcanoDatabaseProvider $databases;

    private ArcanoMigrationManager $migrations;

    private Container $container;

    private ArcanoManager $arcano;

    private int $now = 1_700_000_000;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/nimbus-audit-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/migrations', 0o777, true);
        $this->databases = new ArcanoDatabaseProvider(ArcanoTestDatabase::config($this->directory . '/audit.sqlite'));
        $this->migrations = new ArcanoMigrationManager($this->databases, $this->directory . '/migrations');
        $this->migrations->publish('create_activity_log', AuditTablesMigration::class);
        $this->migrations->migrate();
        $this->container = new Container();
        $this->arcano = new ArcanoManager($this->databases, [
            AuditedPost::class => self::role('audited_post', 'audited_posts'),
            PlainNote::class => self::role('plain_note', 'plain_notes'),
        ], $this->container);
        $database = $this->arcano->database();
        foreach (['audited_posts', 'plain_notes'] as $table) {
            $database->execute("DROP TABLE IF EXISTS {$table}");
            $database->execute("CREATE TABLE {$table} (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, password_hash TEXT NOT NULL, internal TEXT NOT NULL, owner_email TEXT NOT NULL)");
        }
    }

    protected function tearDown(): void
    {
        AuditLog::setDefault(null);
        $this->arcano->database()->execute('DROP TABLE IF EXISTS audited_posts');
        $this->arcano->database()->execute('DROP TABLE IF EXISTS plain_notes');
        $this->migrations->rollback();
        $this->databases->releaseCurrent();
        $this->databases->disconnectIdle();
        foreach (glob($this->directory . '/migrations/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->directory . '/migrations');
        @unlink($this->directory . '/audit.sqlite');
        @rmdir($this->directory);
    }

    public function testEntityChangesAreRecordedWithCauserExclusionsAndMasks(): void
    {
        $log = $this->log(recordRequest: true);
        $this->arcano->observe(new AuditObserver($log));

        $this->container->beginScope([Request::class => new Request('POST', '/posts', [], ['user-agent' => ['Tests/1.0']], '')]);
        $this->container->scopedInstance(AuthContext::class, new AuthContext(new TokenPrincipal('user:7', ['*'], 'j')));
        $post = new AuditedPost();
        $post->title = 'Draft';
        $post->password_hash = 'hash-1';
        $post->internal = 'x';
        $post->owner_email = 'ada@example.com';
        $this->arcano->entityManager()->persist($post)->run();
        $post->title = 'Published';
        $post->owner_email = 'grace@example.com';
        $this->arcano->entityManager()->persist($post)->run();
        $post->password_hash = 'hash-2';
        $post->internal = 'y';
        $this->arcano->entityManager()->persist($post)->run();
        $note = new PlainNote();
        $note->title = 'Not audited';
        $this->arcano->entityManager()->persist($note)->run();
        $this->container->endScope();

        $this->container->beginScope();
        $this->arcano->entityManager()->delete($post)->run();
        $this->container->endScope();

        $entries = $log->forSubject('audited_post', (string) $post->id);
        self::assertSame(['deleted', 'updated', 'created'], array_map(static fn ($entry): ?string => $entry->event, $entries));
        [$deleted, $updated, $created] = $entries;
        self::assertSame(['id' => $post->id, 'title' => 'Draft', 'owner_email' => '***'], $created->attributes());
        self::assertSame('user:7', $created->causer);
        self::assertSame('Tests/1.0', $created->userAgent);
        self::assertSame(['title' => 'Draft', 'owner_email' => '***'], $updated->old());
        self::assertSame(['title' => 'Published', 'owner_email' => '***'], $updated->attributes());
        self::assertNull($deleted->causer, 'The causer of one request does not leak into the next.');
        self::assertSame(['id' => $post->id, 'title' => 'Published', 'owner_email' => '***'], $deleted->old());
        self::assertSame([], $log->forSubject('plain_note'));
        self::assertCount(2, $log->causedBy('user:7'));
        $encoded = json_encode(array_map(static fn ($entry): array => $entry->properties, $entries), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('hash-', $encoded, 'Secrets are never recorded.');
    }

    public function testEntriesRollBackWithTheCallerAndFailuresDoNotBreakIt(): void
    {
        $log = $this->log();
        $this->arcano->observe(new AuditObserver($log));
        $database = $this->arcano->database();

        $database->begin();
        $post = new AuditedPost();
        $post->title = 'Rolled back';
        $this->arcano->entityManager()->persist($post)->run();
        $database->rollback();
        self::assertSame([], $log->inLog('default'), 'The entry rolls back with the application transaction.');
        $this->arcano->orm()->getHeap()->clean();

        $errors = (string) tempnam(sys_get_temp_dir(), 'audit-errors');
        $previous = ini_set('error_log', $errors);
        $database->execute('ALTER TABLE activity_log RENAME TO activity_log_moved');
        try {
            $database->begin();
            $kept = new AuditedPost();
            $kept->title = 'Kept';
            $this->arcano->entityManager()->persist($kept)->run();
            $database->commit();
        } finally {
            $database->execute('ALTER TABLE activity_log_moved RENAME TO activity_log');
            ini_set('error_log', $previous === false ? '' : $previous);
        }
        self::assertSame(1, $database->select()->from('audited_posts')->where('title', 'Kept')->count());
        $logged = (string) file_get_contents($errors);
        @unlink($errors);
        self::assertStringContainsString('the created of ' . AuditedPost::class . ' was not recorded', $logged);
        self::assertStringNotContainsString('Kept', $logged, 'No values reach the error log.');
    }

    public function testManualEntriesQueriesAndPruning(): void
    {
        $app = new App(discoverPackages: false);
        $app->container()->instance(ArcanoDatabaseProvider::class, $this->databases);
        $app->container()->instance(ArcanoManager::class, $this->arcano);
        $app->container()->instance(AuditLog::class, $this->log());
        $app->provider(new AuditServiceProvider());
        $app->boot();
        self::assertNotSame([], $this->arcano->observers());

        $this->container->beginScope();
        $this->container->scopedInstance(AuthContext::class, new AuthContext(new TokenPrincipal('user:1', ['*'], 'a')));
        $id = activity('billing')->performedOn('invoice', 42)->withProperties(['total' => 10])->withProperty('currency', 'BRL')
            ->event('sent')->log('Invoice sent');
        activity()->causedBy('system')->log('Nightly job');
        $this->container->endScope();

        $billing = AuditLog::default()->inLog('billing');
        self::assertCount(1, $billing);
        self::assertSame($id, $billing[0]->id);
        self::assertSame(['total' => 10, 'currency' => 'BRL'], $billing[0]->properties);
        self::assertSame('user:1', $billing[0]->causer);
        self::assertSame('invoice', $billing[0]->subjectType);
        self::assertSame('42', $billing[0]->subjectId);
        self::assertCount(1, AuditLog::default()->causedBy('system'));

        $this->now += 40 * 86_400;
        $console = new Kernel($app, sys_get_temp_dir());
        self::assertSame(0, $console->call('audit:prune', ['--days' => '30', '--log' => 'billing']));
        self::assertSame([], AuditLog::default()->inLog('billing'));
        self::assertCount(1, AuditLog::default()->inLog('default'));
        self::assertSame(1, AuditLog::default()->prune(30));
    }

    private function log(bool $recordRequest = false): AuditLog
    {
        return new AuditLog(
            $this->databases,
            $this->container,
            $this->arcano,
            recordIpAddress: $recordRequest,
            recordUserAgent: $recordRequest,
            clock: fn (): int => $this->now,
        );
    }

    /** @return array<int, mixed> */
    private static function role(string $role, string $table): array
    {
        return [
            Schema::ROLE => $role,
            Schema::MAPPER => Mapper::class,
            Schema::DATABASE => 'default',
            Schema::TABLE => $table,
            Schema::PRIMARY_KEY => 'id',
            Schema::COLUMNS => ['id', 'title', 'password_hash', 'internal', 'owner_email'],
            Schema::TYPECAST => ['id' => 'int'],
            Schema::SCHEMA => [],
            Schema::RELATIONS => [],
        ];
    }
}

class AuditedPost
{
    use Auditable;

    public ?int $id = null;

    public string $title = '';

    public string $password_hash = '';

    public string $internal = '';

    public string $owner_email = '';

    public function auditExclude(): array
    {
        return ['internal'];
    }

    public function auditMask(): array
    {
        return ['owner_email'];
    }
}

class PlainNote
{
    public ?int $id = null;

    public string $title = '';

    public string $password_hash = '';

    public string $internal = '';

    public string $owner_email = '';
}
