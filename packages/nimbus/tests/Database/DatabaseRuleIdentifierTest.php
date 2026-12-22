<?php

declare(strict_types=1);

namespace Nimbus\Tests\Database;

use Arcano\ORM\ORM;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Database\ArcanoPresenceVerifier;
use Nimbus\Database\DatabaseConfig;
use Nimbus\Validation\ExistsRule;
use Nimbus\Validation\Rule;
use Nimbus\Validation\TableReference;
use Nimbus\Validation\UniqueRule;
use Nimbus\Validation\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The table and column names of the `unique` and `exists` rules reach the SQL as identifiers,
 * so a value from the request in a string rule (`'unique:users,email,' . $id`) must never
 * become SQL: anything but a plain (dotted) identifier is refused before the query runs.
 */
#[CoversClass(UniqueRule::class)]
#[CoversClass(ExistsRule::class)]
#[CoversClass(TableReference::class)]
#[CoversClass(ArcanoPresenceVerifier::class)]
final class DatabaseRuleIdentifierTest extends TestCase
{
    private ?string $path = null;

    /** @var list<string> */
    private array $queries = [];

    protected function setUp(): void
    {
        if (!class_exists(ORM::class)) {
            self::markTestSkipped('pushinbr/arcano is not installed.');
        }
        $this->path = tempnam(sys_get_temp_dir(), 'arcano') ?: null;
    }

    protected function tearDown(): void
    {
        Validator::usePresenceVerifier(null);
        if ($this->path !== null) {
            @unlink($this->path);
        }
    }

    /**
     * The blind oracle of the report: with `$id = '0,char(48+(COND))'` the rule used to compile to
     * `WHERE "email" = ? AND char(48+(COND)) != ?`, so the 422/200 answer leaked COND bit by bit.
     */
    public function testARequestValueInTheExceptSlotCannotInjectAnIdColumnExpression(): void
    {
        $manager = $this->usersWithAVictim();

        foreach (['1=1', '1=0', 'substr(password,1,1)=char(36)'] as $condition) {
            $id = '0,char(48+(' . $condition . '))';
            try {
                Validator::make(
                    ['email' => 'victim@example.com'],
                    ['email' => 'required|email|unique:users,email,' . $id],
                )->errors();
                self::fail("The id column `char(48+({$condition}))` reached the query.");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('identifier', $e->getMessage());
                self::assertStringNotContainsString($condition, $e->getMessage(), 'The message must not echo the request value.');
            }
        }
        self::assertSame([], $this->queries, 'No SQL runs for a rule with an invalid identifier.');
        $manager->releaseCurrentRequest();
    }

    /** @return iterable<string, array{string}> */
    public static function injectedRules(): iterable
    {
        yield 'expression as the id column' => ['unique:users,email,5,id) OR (1=1'];
        yield 'function call as the id column' => ['unique:users,email,5,hex(password)'];
        yield 'quote in the id column' => ["unique:users,email,5,id'--"];
        yield 'expression as the column' => ['unique:users,lower(email)'];
        yield 'space in the column' => ['unique:users,email OR 1'];
        yield 'expression as the table' => ['unique:(select 1)'];
        yield 'subquery in the exists table' => ['exists:users u join secrets s,email'];
        yield 'empty id column' => ['unique:users,email,5,'];
        yield 'leading digit' => ['exists:users,1email'];
        yield 'empty dotted segment' => ['exists:users,users..email'];
    }

    #[DataProvider('injectedRules')]
    public function testAnythingButAnIdentifierIsRefusedBeforeTheQuery(string $rule): void
    {
        $this->usersWithAVictim();

        try {
            Validator::make(['email' => 'victim@example.com'], ['email' => $rule])->errors();
            self::fail("{$rule} reached the query.");
        } catch (\InvalidArgumentException) {
        }
        self::assertSame([], $this->queries);
    }

    /**
     * The query builder quotes `a.b` as `"a"."b"` and drops anything after a second dot, so
     * `app.users.email` would have queried the column `users` of the table `app` without error.
     *
     * @return iterable<string, array{\Closure(): mixed}>
     */
    public static function threePartNames(): iterable
    {
        yield 'string rule column' => [static fn () => new UniqueRule('users', 'app.users.email')];
        yield 'string rule id column' => [static fn () => Rule::unique('users', 'email')->ignore(1, 'app.users.id')];
        yield 'table after the connection' => [static fn () => Rule::exists('default.app.users.x', 'id')];
        yield 'where column' => [static fn () => Rule::exists('users', 'id')->where('app.users.is_active', 1)];
        yield 'verifier table' => [static fn () => (new ArcanoPresenceVerifier(new ArcanoManager(
            new ArcanoDatabaseProvider(new DatabaseConfig('default', ['default' => ['driver' => 'sqlite', 'database' => ':memory:']])),
            [],
            new Container(),
        )))->count('app.users.x', 'email', ['a'])];
    }

    /** @param \Closure(): mixed $build */
    #[DataProvider('threePartNames')]
    public function testANameTheQueryBuilderWouldTruncateIsRefused(\Closure $build): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('identifier');
        $build();
    }

    public function testAColumnTakenFromAnArbitraryInputKeyIsRefused(): void
    {
        $this->usersWithAVictim();

        // `exists:users` takes the column from the field name, and `meta.*` lets the client pick it.
        $this->expectException(\InvalidArgumentException::class);
        Validator::make(['meta' => ['email) OR (1=1' => 'x']], ['meta.*' => 'exists:users'])->errors();
    }

    public function testTheFluentRulesRefuseExpressionsToo(): void
    {
        foreach ([
            static fn () => Rule::unique('users', 'email')->ignore(5, 'char(48+(1=1))'),
            static fn () => Rule::unique('users', 'email')->where('active=1 OR 1', 1),
            static fn () => Rule::exists('users', 'email')->where('1=1 --', 1),
            static fn () => Rule::exists('users', 'count(*)'),
            static fn () => new UniqueRule('users;drop table users', 'email'),
            static fn () => new ExistsRule('users', 'email', ['a b' => 1]),
        ] as $index => $build) {
            try {
                $build();
                self::fail("Case {$index} accepted an expression as an identifier.");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('identifier', $e->getMessage());
            }
        }
    }

    public function testATableNameReachesTheAutoloadersOnlyWhenItIsShapedLikeAClass(): void
    {
        $asked = [];
        $spy = static function (string $class) use (&$asked): void {
            $asked[] = $class;
        };
        spl_autoload_register($spy);
        try {
            foreach (['App\\..\\..\\..\\tmp\\payload', 'users/../x', 'App\\Models\\Missing'] as $table) {
                try {
                    Rule::exists($table, 'id');
                    self::fail('Not a table name.');
                } catch (\InvalidArgumentException) {
                }
            }
        } finally {
            spl_autoload_unregister($spy);
        }
        self::assertSame(['App\\Models\\Missing'], $asked);

        $this->expectExceptionMessage('not an entity class');
        Rule::exists(self::class, 'id');
    }

    public function testTheVerifierRefusesExpressionsFromAnyCaller(): void
    {
        $verifier = new ArcanoPresenceVerifier($this->usersWithAVictim());

        $this->expectException(\InvalidArgumentException::class);
        $verifier->count('users', 'email', ['victim@example.com'], ignoreColumn: 'char(48+(1=1))', ignoreValue: '0');
    }

    public function testLegitimateIdentifiersKeepWorking(): void
    {
        $this->usersWithAVictim();
        $data = ['email' => 'victim@example.com', 'other' => 'victim@example.com', 'id' => '1'];

        self::assertSame([], Validator::make($data, [
            // Ignoring the victim's own row, by `id`, by `uuid` and by a table-qualified column.
            'email' => 'unique:users,email,1,id',
            'other' => ['unique:users,email,u-1,uuid', Rule::unique('users', 'users.email')->ignore(1, 'users.id')],
            'id' => ['exists:users,id', 'exists:default.users,id', Rule::exists('users', '_id_alias')->where('users.is_active', 1)],
        ])->errors());

        self::assertSame(
            ['email' => ['The email has already been taken.']],
            Validator::make($data, ['email' => 'unique:users,email,2,id'])->errors(),
        );
        self::assertSame(
            ['email' => ['The email has already been taken.']],
            Validator::make($data, ['email' => 'unique:users,email,NULL,id'])->errors(),
        );
        self::assertNotSame([], $this->queries);
    }

    private function usersWithAVictim(): ArcanoManager
    {
        $databases = new ArcanoDatabaseProvider(new DatabaseConfig('default', ['default' => [
            'driver' => 'sqlite',
            'database' => $this->path,
        ]]));
        $manager = new ArcanoManager($databases, [], new Container());
        $database = $manager->database();
        $database->execute('DROP TABLE IF EXISTS users');
        $database->execute(
            'CREATE TABLE users (id INTEGER PRIMARY KEY, uuid TEXT NOT NULL, email TEXT NOT NULL, '
            . 'password TEXT NOT NULL, is_active INTEGER NOT NULL, _id_alias INTEGER NOT NULL)',
        );
        $database->execute(
            "INSERT INTO users (id, uuid, email, password, is_active, _id_alias) "
            . "VALUES (1, 'u-1', 'victim@example.com', '\$2y\$12\$SecretHash', 1, 1)",
        );
        $this->queries = [];
        $record = function (string $query): void {
            $this->queries[] = $query;
        };
        Validator::usePresenceVerifier(new class ($manager, $record) implements \Nimbus\Validation\PresenceVerifier {
            /** @param \Closure(string): void $record */
            public function __construct(private ArcanoManager $manager, private \Closure $record)
            {
            }

            public function count(
                string $table,
                string $column,
                array $values,
                array $wheres = [],
                ?string $ignoreColumn = null,
                string|int|null $ignoreValue = null,
                ?string $connection = null,
            ): int {
                ($this->record)("{$table}.{$column}");
                return (new ArcanoPresenceVerifier($this->manager))
                    ->count($table, $column, $values, $wheres, $ignoreColumn, $ignoreValue, $connection);
            }
        });
        return $manager;
    }
}
