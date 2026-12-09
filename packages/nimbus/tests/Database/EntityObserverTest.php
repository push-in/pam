<?php

declare(strict_types=1);

namespace Nimbus\Tests\Database;

use Arcano\ORM\Mapper\Mapper;
use Arcano\ORM\Schema;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Database\EntityChange;
use Nimbus\Database\EntityChangeType;
use Nimbus\Database\EntityObserver;
use Nimbus\Database\ObservedEntityManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ArcanoManager::class)]
#[CoversClass(EntityChange::class)]
#[CoversClass(ObservedEntityManager::class)]
final class EntityObserverTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'observer');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testObserversSeeCreatedUpdatedAndDeletedEntities(): void
    {
        $manager = new ArcanoManager(new ArcanoDatabaseProvider(ArcanoTestDatabase::config($this->path)), [
            ObservedRecord::class => [
                Schema::ROLE => 'observed_record',
                Schema::MAPPER => Mapper::class,
                Schema::DATABASE => 'default',
                Schema::TABLE => 'observed_records',
                Schema::PRIMARY_KEY => 'id',
                Schema::COLUMNS => ['id', 'title', 'votes'],
                Schema::TYPECAST => ['id' => 'int', 'votes' => 'int'],
                Schema::SCHEMA => [],
                Schema::RELATIONS => [],
            ],
        ]);
        $manager->database()->execute('CREATE TABLE observed_records (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, votes INTEGER NOT NULL)');
        self::assertNotInstanceOf(ObservedEntityManager::class, $manager->entityManager());

        $observer = new RecordingObserver();
        $manager->observe($observer);
        $manager->observe(new RecordingObserver());
        self::assertCount(1, $manager->observers(), 'An observer class is registered once.');

        $record = new ObservedRecord();
        $record->title = 'First';
        $manager->entityManager()->persist($record)->run();
        $record->votes = 3;
        $manager->entityManager()->persist($record)->run();
        $manager->entityManager()->persist($record)->run();
        $manager->entityManager()->delete($record)->run();

        self::assertSame(
            [EntityChangeType::Created, EntityChangeType::Updated, EntityChangeType::Deleted],
            array_map(static fn (EntityChange $change): EntityChangeType => $change->type, $observer->changes),
            'An unchanged entity is not reported.',
        );
        [$created, $updated, $deleted] = $observer->changes;
        self::assertSame('observed_record', $created->role);
        self::assertSame([], $created->before);
        self::assertSame('First', $created->after['title'] ?? null);
        self::assertSame(['votes'], $updated->changedFields());
        self::assertSame(0, $updated->before['votes'] ?? null);
        self::assertSame(3, $updated->after['votes'] ?? null);
        self::assertSame([], $deleted->after);
        self::assertSame(3, $deleted->before['votes'] ?? null);
        self::assertSame('2026-01-02T03:04:05.000+00:00', EntityChange::normalize(new \DateTimeImmutable('2026-01-02 03:04:05 UTC')));
    }
}

class ObservedRecord
{
    public ?int $id = null;

    public string $title = '';

    public int $votes = 0;
}

final class RecordingObserver implements EntityObserver
{
    /** @var list<EntityChange> */
    public array $changes = [];

    public function observed(EntityChange $change): void
    {
        $this->changes[] = $change;
    }
}
