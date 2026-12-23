<?php

declare(strict_types=1);

namespace Nimbus\Tests\Database;

use Arcano\ORM\Mapper\Mapper;
use Arcano\ORM\ORM;
use Arcano\ORM\Relation;
use Arcano\ORM\Schema;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Database\DatabaseConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * firstOrCreate(), createOrFirst() and updateOrCreate() hand the keys of `$attributes` to
 * `Select::where()` as identifiers, and the query builder keeps a key that is not a plain name as
 * a raw expression. An app passing request data whole (`RequestData::all($request)`) let the
 * client pick the key and read any column bit by bit (board push-in/pam-team#1050).
 */
#[CoversClass(ArcanoManager::class)]
final class ArcanoUpsertKeysTest extends TestCase
{
    /** The seg oracle: true when the secret of row 1 starts with "S" (char 83). */
    private const ORACLE_TRUE = 'id*0+(substr(secret,1,1)=char(83))';

    private const ORACLE_FALSE = 'id*0+(substr(secret,1,1)=char(84))';

    private ?string $path = null;

    protected function setUp(): void
    {
        if (!class_exists(ORM::class)) {
            self::markTestSkipped('pushinbr/arcano is not installed.');
        }
        $this->path = tempnam(sys_get_temp_dir(), 'arcano') ?: null;
    }

    protected function tearDown(): void
    {
        if ($this->path !== null) {
            @unlink($this->path);
        }
    }

    /** @return iterable<string, array{string, array<array-key, mixed>, array<array-key, mixed>}> */
    public static function refusedKeys(): iterable
    {
        foreach (['firstOrCreate', 'createOrFirst', 'updateOrCreate'] as $method) {
            yield "{$method}: oracle (true)" => [$method, [self::ORACLE_TRUE => 1], []];
            yield "{$method}: oracle (false)" => [$method, [self::ORACLE_FALSE => 1], []];
            yield "{$method}: row picker" => [$method, ['(id=1)*1' => 1], ['email' => 'x@example.com']];
            yield "{$method}: column name, not field" => [$method, ['owner_id' => 1], []];
            yield "{$method}: relation path" => [$method, ['owner.name' => 'acme'], []];
            yield "{$method}: relation in attributes" => [$method, ['owner' => 1], []];
            yield "{$method}: list key" => [$method, ['a@example.com'], []];
            yield "{$method}: injected value key" => [$method, ['email' => 'b@example.com'], [self::ORACLE_TRUE => 1]];
        }
    }

    /**
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed> $values
     */
    #[DataProvider('refusedKeys')]
    public function testAKeyThatIsNotAFieldIsRefusedBeforeAnyQuery(string $method, array $attributes, array $values): void
    {
        $manager = $this->manager();
        $before = $this->table($manager);
        $queries = $this->countQueries($manager);

        try {
            $manager->{$method}(KeyAccount::class, $attributes, $values);
            self::fail('The key must be refused.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('take entity field names', $error->getMessage());
        }

        self::assertSame(0, $queries(), 'no SQL ran');
        self::assertSame($before, $this->table($manager), 'no row found, written or inserted');
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function refusedValues(): iterable
    {
        foreach (['firstOrCreate', 'createOrFirst', 'updateOrCreate'] as $method) {
            // What a JSON body {"email":{"like":"%"}} or a form field email[like]=% decodes to.
            yield "{$method}: like any" => [$method, ['email' => ['like' => '%']]];
            yield "{$method}: like oracle" => [$method, ['email' => ['like' => '%'], 'secret' => ['like' => 'S%']]];
            yield "{$method}: comparison" => [$method, ['id' => ['>' => 0]]];
            yield "{$method}: in list" => [$method, ['email' => ['in' => ['a@example.com', 'b@example.com']]]];
            yield "{$method}: list value" => [$method, ['email' => ['a@example.com']]];
            yield "{$method}: raw fragment (Stringable)" => [$method, ['id' => new \Arcano\Database\Injection\Fragment('id')]];
            yield "{$method}: parameter" => [$method, ['email' => new \Arcano\Database\Injection\Parameter(['a@example.com'])]];
            yield "{$method}: plain object" => [$method, ['email' => new \stdClass()]];
            yield "{$method}: closure" => [$method, ['email' => static fn () => null]];
        }
    }

    /** @param array<string, mixed> $attributes */
    #[DataProvider('refusedValues')]
    public function testAValueThatIsNotAPlainValueIsRefusedBeforeAnyQuery(string $method, array $attributes): void
    {
        $manager = $this->manager();
        $before = $this->table($manager);
        $queries = $this->countQueries($manager);

        try {
            $manager->{$method}(KeyAccount::class, $attributes, ['secret' => 'PWNED']);
            self::fail('The value must be refused.');
        } catch (\InvalidArgumentException $error) {
            $message = $error->getMessage();
            self::assertStringContainsString('match on plain values', $message);
            self::assertStringNotContainsString('%', $message, 'the value is not echoed');
            self::assertStringNotContainsString('a@example.com', $message, 'the value is not echoed');
        }

        self::assertSame(0, $queries(), 'no SQL ran');
        self::assertSame($before, $this->table($manager), 'no row found, written or inserted');
    }

    public function testPlainValueTypesKeepMatching(): void
    {
        $manager = $this->manager();
        $email = new class () implements \Stringable {
            public function __toString(): string
            {
                return 'a@example.com';
            }
        };

        self::assertSame(1, $manager->firstOrCreate(KeyAccount::class, ['email' => $email])->id);
        self::assertSame(1, $manager->firstOrCreate(KeyAccount::class, ['email' => KeyEmail::A])->id);
        self::assertSame(1, $manager->firstOrCreate(KeyAccount::class, ['id' => 1, 'ownerId' => 1])->id);
        self::assertSame(1, $manager->firstOrCreate(KeyAccount::class, ['email' => 'a@example.com', 'ownerId' => 1.0])->id);
        $created = $manager->firstOrCreate(KeyAccount::class, ['email' => 'n@example.com', 'ownerId' => null], ['secret' => 'N']);
        self::assertNotSame(1, $created->id);
        self::assertNull($created->ownerId);

        // A date is bound as one parameter, in the driver's datetime format.
        $stamp = new \DateTimeImmutable('2026-12-23 10:00:00', new \DateTimeZone('UTC'));
        $manager->database()->execute("INSERT INTO key_accounts (email, secret) VALUES ('2026-12-23 10:00:00', 'D')");
        self::assertSame('D', $manager->firstOrCreate(KeyAccount::class, ['email' => $stamp])->secret);
    }

    public function testTheMessageQuotesTheKeyWithoutMarkupOrNewlines(): void
    {
        $manager = $this->manager();
        $key = "<b>email</b>\nX-Injected: 1" . str_repeat('a', 100);

        try {
            $manager->firstOrCreate(KeyAccount::class, [$key => 1]);
            self::fail('The key must be refused.');
        } catch (\InvalidArgumentException $error) {
            $message = $error->getMessage();
            self::assertStringNotContainsString('<b>', $message);
            self::assertStringNotContainsString("\n", $message);
            self::assertStringContainsString('\u003Cb\u003Eemail\u003C/b\u003E\nX-Injected', $message);
            self::assertStringContainsString('..."', $message, 'a long key is cut');
            self::assertStringEndsWith('is not a field of ' . KeyAccount::class . '.', $message);
        }
    }

    public function testFieldNamesKeepWorkingIncludingAMappedColumnAndARelationValue(): void
    {
        $manager = $this->manager();
        $owner = $manager->firstOrCreate(KeyOwner::class, ['name' => 'globex']);
        self::assertInstanceOf(KeyOwner::class, $owner);

        $found = $manager->firstOrCreate(KeyAccount::class, ['email' => 'a@example.com']);
        self::assertSame(1, $found->id);

        $byMappedField = $manager->firstOrCreate(KeyAccount::class, ['ownerId' => 1]);
        self::assertSame(1, $byMappedField->id);

        $created = $manager->createOrFirst(KeyAccount::class, ['email' => 'c@example.com'], ['secret' => 'T', 'owner' => $owner]);
        $manager->releaseCurrentRequest();
        self::assertNotNull($created->id);
        $row = $manager->database()->select(['owner_id', 'secret'])->from('key_accounts')->where('email', 'c@example.com')->fetchAll();
        self::assertSame([['owner_id' => $owner->id, 'secret' => 'T']], $row);

        $updated = $manager->updateOrCreate(KeyAccount::class, ['email' => 'a@example.com'], ['secret' => 'U']);
        self::assertSame(1, $updated->id);
        self::assertSame('U', $manager->database()->select('secret')->from('key_accounts')->where('id', 1)->fetchAll()[0]['secret']);
    }

    public function testAChildEntityAlsoTakesTheFieldsOfItsParent(): void
    {
        $manager = $this->manager();

        $admin = $manager->firstOrCreate(KeyAdmin::class, ['email' => 'root@example.com', 'level' => 3], ['secret' => 'R']);

        self::assertInstanceOf(KeyAdmin::class, $admin);
        self::assertSame(3, $admin->level);
        $this->expectException(\InvalidArgumentException::class);
        $manager->firstOrCreate(KeyAccount::class, ['level' => 3]);
    }

    public function testAnUnknownRoleIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is not an Arcano role');
        $this->manager()->firstOrCreate('no_such_role', ['email' => 'a@example.com']);
    }

    private function manager(): ArcanoManager
    {
        $databases = new ArcanoDatabaseProvider(new DatabaseConfig('default', ['default' => [
            'driver' => 'sqlite',
            'database' => $this->path,
        ]]));
        $manager = new ArcanoManager($databases, self::schema(), new Container());
        $database = $manager->database();
        $database->execute('CREATE TABLE key_owners (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE)');
        $database->execute(
            'CREATE TABLE key_accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, '
            . 'secret TEXT NOT NULL, owner_id INTEGER NULL)',
        );
        $database->execute('CREATE TABLE key_admins (id INTEGER PRIMARY KEY, level INTEGER NOT NULL)');
        $database->execute("INSERT INTO key_accounts (email, secret, owner_id) VALUES ('a@example.com', 'S3cret', 1)");
        return $manager;
    }

    /** @return list<array<string, mixed>> */
    private function table(ArcanoManager $manager): array
    {
        /** @var list<array<string, mixed>> */
        return $manager->database()->select()->from('key_accounts')->orderBy('id')->fetchAll();
    }

    /** @return \Closure(): int The statements run on the connection since this call. */
    private function countQueries(ArcanoManager $manager): \Closure
    {
        $logger = new class () extends \Psr\Log\AbstractLogger {
            public int $count = 0;

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                ++$this->count;
            }
        };
        $driver = $manager->database()->getDriver();
        self::assertInstanceOf(\Psr\Log\LoggerAwareInterface::class, $driver);
        $driver->setLogger($logger);
        return static fn (): int => $logger->count;
    }

    /** @return array<class-string, array<int, mixed>> */
    private static function schema(): array
    {
        return [
            KeyOwner::class => [
                Schema::ROLE => 'key_owner',
                Schema::MAPPER => Mapper::class,
                Schema::DATABASE => 'default',
                Schema::TABLE => 'key_owners',
                Schema::PRIMARY_KEY => 'id',
                Schema::COLUMNS => ['id', 'name'],
                Schema::TYPECAST => ['id' => 'int'],
                Schema::SCHEMA => [],
                Schema::RELATIONS => [],
            ],
            KeyAccount::class => [
                Schema::ROLE => 'key_account',
                Schema::MAPPER => Mapper::class,
                Schema::DATABASE => 'default',
                Schema::TABLE => 'key_accounts',
                Schema::PRIMARY_KEY => 'id',
                Schema::COLUMNS => ['id' => 'id', 'email' => 'email', 'secret' => 'secret', 'ownerId' => 'owner_id'],
                Schema::TYPECAST => ['id' => 'int', 'ownerId' => 'int'],
                Schema::SCHEMA => [],
                Schema::RELATIONS => [
                    'owner' => [
                        Relation::TYPE => Relation::BELONGS_TO,
                        Relation::TARGET => KeyOwner::class,
                        Relation::LOAD => Relation::LOAD_PROMISE,
                        Relation::SCHEMA => [
                            Relation::CASCADE => true,
                            Relation::NULLABLE => true,
                            Relation::INNER_KEY => 'ownerId',
                            Relation::OUTER_KEY => 'id',
                        ],
                    ],
                ],
            ],
            KeyAdmin::class => [
                Schema::ROLE => 'key_admin',
                Schema::MAPPER => Mapper::class,
                Schema::DATABASE => 'default',
                Schema::TABLE => 'key_admins',
                Schema::PRIMARY_KEY => 'id',
                Schema::PARENT => KeyAccount::class,
                Schema::PARENT_KEY => 'id',
                Schema::COLUMNS => ['id', 'level'],
                Schema::TYPECAST => ['id' => 'int', 'level' => 'int'],
                Schema::SCHEMA => [],
                Schema::RELATIONS => [],
            ],
        ];
    }
}

class KeyOwner
{
    public ?int $id = null;

    public string $name = '';
}

class KeyAccount
{
    public ?int $id = null;

    public string $email = '';

    public string $secret = '';

    public ?int $ownerId = null;

    public ?KeyOwner $owner = null;
}

enum KeyEmail: string
{
    case A = 'a@example.com';
}

class KeyAdmin extends KeyAccount
{
    public int $level = 0;
}
