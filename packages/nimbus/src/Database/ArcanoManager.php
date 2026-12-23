<?php

declare(strict_types=1);

namespace Nimbus\Database;

use Arcano\Database\DatabaseInterface;
use Arcano\Database\DatabaseManager;
use Arcano\Database\Injection\FragmentInterface;
use Arcano\Database\Injection\ParameterInterface;
use Arcano\ORM\EntityManager;
use Arcano\ORM\EntityManagerInterface;
use Arcano\ORM\Factory;
use Arcano\ORM\Mapper\Mapper;
use Arcano\ORM\ORM;
use Arcano\ORM\ORMInterface;
use Arcano\ORM\RepositoryInterface;
use Arcano\ORM\Schema;
use Arcano\ORM\SchemaInterface;
use Arcano\ORM\Select;
use Arcano\ORM\Select\Repository;
use Arcano\ORM\Select\ScopeInterface;
use Nimbus\Container\Container;
use Nimbus\Transactions\TransactionManager;

/**
 * Arcano ORM for PAM: every request Fiber gets its own connections and identity map.
 * The ORM follows its connection set through the worker pool; its identity map is
 * emptied when the request ends.
 */
final class ArcanoManager implements TransactionManager
{
    /** @var \WeakMap<DatabaseManager, ORMInterface> */
    private \WeakMap $orms;

    /** @var \WeakMap<ORMInterface, array<string, Repository<object>>> Select prototypes by role. */
    private \WeakMap $selects;

    private SchemaInterface $schema;

    /** @var list<EntityObserver> */
    private array $observers = [];

    /** @var array<string, array{fields: array<string, true>, relations: array<string, true>}> By resolved role. */
    private array $fieldNames = [];

    /** @param SchemaInterface|array<array-key, array<int, mixed>> $schema */
    public function __construct(
        private readonly ArcanoDatabaseProvider $databases,
        SchemaInterface|array $schema,
        private readonly ?Container $container = null,
    ) {
        $this->orms = new \WeakMap();
        $this->selects = new \WeakMap();
        $this->schema = is_array($schema) ? new Schema($schema) : $schema;
    }

    public function database(\UnitEnum|string|null $name = null): DatabaseInterface
    {
        return $this->databases->database($name);
    }

    public function orm(): ORMInterface
    {
        $manager = $this->databases->manager();
        return $this->orms[$manager] ??= new ORM(new Factory($manager), $this->schema);
    }

    /**
     * @param class-string|non-empty-string $role
     * @return RepositoryInterface<object>
     */
    public function repository(string $role): RepositoryInterface
    {
        return $this->orm()->getRepository($role);
    }

    /**
     * A query over the entities of a role, with relation loading (`load()`), filters and paging.
     *
     * @param class-string|non-empty-string $role
     * @return Select<object>
     */
    public function select(string $role): Select
    {
        $orm = $this->orm();
        if ($this->schema->define($this->schema->resolveAlias($role) ?? $role, SchemaInterface::SCOPE) !== null) {
            // Scoped roles (tenants, soft deletes) build their query from scratch every time, under
            // the scope of the role as repositories do: a Select does not mount it by itself.
            return (new Select($orm, $role))->scope($orm->getSource($role)->getScope());
        }
        // Clones of one prototype per ORM share its loader until they change it and the cached
        // statements of their query shapes, so a repeated query skips the loader build and compile.
        $prototypes = $this->selects[$orm] ?? [];
        if (!isset($prototypes[$role])) {
            $prototypes[$role] = new Repository(new Select($orm, $role));
            $this->selects[$orm] = $prototypes;
        }

        return $prototypes[$role]->select();
    }

    /**
     * A new unit of work over the identity map of the current request. With observers
     * registered (`observe()`), they see the entities it writes after each successful run().
     */
    public function entityManager(): EntityManagerInterface
    {
        return $this->observers === []
            ? new EntityManager($this->orm())
            : new ObservedEntityManager($this->orm(), $this->observers);
    }

    /**
     * Reports the entities written through `entityManager()` (and `firstOrCreate()`,
     * `createOrFirst()`, `updateOrCreate()`) to `$observer` after each successful run: created,
     * updated (at least one changed field) or deleted, with the values before and after.
     * An observer class is registered once. Register them at boot, not per request.
     */
    public function observe(EntityObserver $observer): void
    {
        foreach ($this->observers as $registered) {
            if ($registered::class === $observer::class) {
                return;
            }
        }
        $this->observers[] = $observer;
    }

    /** @return list<EntityObserver> */
    public function observers(): array
    {
        return $this->observers;
    }

    /**
     * The entity matching `$attributes`, or a new one with `$attributes + $values` inserted
     * now (Laravel `firstOrCreate`). Keys are entity field names; `$values` may also set
     * relations. Any other key, or an `$attributes` value that is not a scalar, null, date, enum
     * or Stringable (an array would be read as operator => operand), throws
     * `InvalidArgumentException` before a query is built: never pass request data whole as
     * `$attributes` (take `RequestData::only([...])` or fixed field names).
     *
     * Concurrent callers are safe when a unique index covers `$attributes`: the insert that
     * loses the race fails on the index (inside a savepoint when a transaction is open) and the
     * row the winner wrote is returned, as Laravel's `createOrFirst()` does.
     *
     * @template T of object
     * @param class-string<T>|non-empty-string $role
     * @param non-empty-array<string, mixed> $attributes
     * @param array<string, mixed> $values
     * @return ($role is class-string<T> ? T : object)
     */
    public function firstOrCreate(string $role, array $attributes, array $values = []): object
    {
        $this->assertFieldKeys($role, $attributes, $values);
        return $this->first($role, $attributes) ?? $this->createOrFirst($role, $attributes, $values);
    }

    /**
     * Inserts `$attributes + $values`; when a unique index rejects it, returns the existing
     * row matching `$attributes` instead (Laravel `createOrFirst`). Keys as in `firstOrCreate()`.
     *
     * @template T of object
     * @param class-string<T>|non-empty-string $role
     * @param non-empty-array<string, mixed> $attributes
     * @param array<string, mixed> $values
     * @return ($role is class-string<T> ? T : object)
     */
    public function createOrFirst(string $role, array $attributes, array $values = []): object
    {
        $this->assertFieldKeys($role, $attributes, $values);
        $orm = $this->orm();
        $entity = $orm->make($role, [...$attributes, ...$values]);
        try {
            $this->entityManager()->persist($entity)->run();
            return $entity;
        } catch (\Throwable $error) {
            if (!self::violatesConstraint($error)) {
                throw $error;
            }
            $orm->getHeap()->detach($entity);
            return $this->first($role, $attributes) ?? throw $error;
        }
    }

    /**
     * Updates the entity matching `$attributes` with `$values`, or inserts both (Laravel
     * `updateOrCreate`); race-safe under a unique index on `$attributes` like `firstOrCreate()`.
     * Keys as in `firstOrCreate()`.
     *
     * @template T of object
     * @param class-string<T>|non-empty-string $role
     * @param non-empty-array<string, mixed> $attributes
     * @param array<string, mixed> $values
     * @return ($role is class-string<T> ? T : object)
     */
    public function updateOrCreate(string $role, array $attributes, array $values = []): object
    {
        $this->assertFieldKeys($role, $attributes, $values);
        $entity = $this->first($role, $attributes);
        if ($entity === null) {
            $entity = $this->createOrFirst($role, $attributes, $values);
            // A row another worker inserted first still receives the values.
            if ($this->matches($entity, $values)) {
                return $entity;
            }
        }
        if ($values === []) {
            return $entity;
        }
        $this->orm()->getMapper($entity)->hydrate($entity, $values);
        $this->entityManager()->persist($entity)->run();
        return $entity;
    }

    /**
     * @param class-string|non-empty-string $role
     * @param array<string, mixed> $attributes
     */
    private function first(string $role, array $attributes): ?object
    {
        if ($attributes === []) {
            throw new \InvalidArgumentException('firstOrCreate and updateOrCreate need the attributes to match.');
        }
        return $this->select($role)->where($attributes)->fetchOne();
    }

    /**
     * The keys of `$attributes` go to `Select::where()` as identifiers, which the query builder
     * passes through as raw expressions when they are not plain names (`id*0+(...)`): only field
     * names of the role (and of its inheritance parents) may match, and `$values` may also name
     * relations. Checked before any query, so a request-chosen key never reaches the SQL.
     *
     * The values of `$attributes` must be plain values too: `Select::where()` reads an array as
     * operator => operand (`['like' => 'S%']`, `['>' => 0]`, `['in' => [...]]`), which a request
     * body or `a[like]=S%` form field yields even through `RequestData::only()`, and passes a
     * fragment through as raw SQL. `$values` only go to `make()`/`hydrate()`, never to the WHERE.
     *
     * @param class-string|non-empty-string $role
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed> $values
     */
    private function assertFieldKeys(string $role, array $attributes, array $values): void
    {
        $names = $this->fieldNames($role);
        foreach ($attributes as $key => $value) {
            if (!is_string($key) || !isset($names['fields'][$key])) {
                throw new \InvalidArgumentException(self::unknownKey($role, $key, 'field'));
            }
            if (!self::isMatchValue($value)) {
                throw new \InvalidArgumentException(
                    'firstOrCreate, createOrFirst and updateOrCreate match on plain values: '
                    . self::quoteKey($key) . " of {$role} must be a scalar, null, a date, an enum or a"
                    . ' Stringable, not ' . get_debug_type($value) . '.',
                );
            }
        }
        foreach ($values as $key => $_) {
            if (!is_string($key) || (!isset($names['fields'][$key]) && !isset($names['relations'][$key]))) {
                throw new \InvalidArgumentException(self::unknownKey($role, $key, 'field or relation'));
            }
        }
    }

    /**
     * @param class-string|non-empty-string $role
     * @return array{fields: array<string, true>, relations: array<string, true>}
     */
    private function fieldNames(string $role): array
    {
        $resolved = $this->schema->resolveAlias($role) ?? $role;
        if (isset($this->fieldNames[$resolved])) {
            return $this->fieldNames[$resolved];
        }
        if (!$this->schema->defines($resolved)) {
            throw new \InvalidArgumentException("{$role} is not an Arcano role.");
        }
        $fields = [];
        $relations = [];
        // Joined-table inheritance: a child entity also has the fields of its parents.
        for ($current = $resolved, $depth = 0; is_string($current) && $depth < 32; ++$depth) {
            $columns = $this->schema->define($current, SchemaInterface::COLUMNS);
            foreach (is_array($columns) ? $columns : [] as $key => $column) {
                $field = is_string($key) ? $key : $column;
                if (is_string($field)) {
                    $fields[$field] = true;
                }
            }
            $defined = $this->schema->define($current, SchemaInterface::RELATIONS);
            foreach (is_array($defined) ? $defined : [] as $relation => $_) {
                $relations[(string) $relation] = true;
            }
            $parent = $this->schema->define($current, SchemaInterface::PARENT);
            $current = is_string($parent) ? ($this->schema->resolveAlias($parent) ?? $parent) : null;
        }

        return $this->fieldNames[$resolved] = ['fields' => $fields, 'relations' => $relations];
    }

    /**
     * Allowlist of what the driver binds as one parameter. Fragments (`Fragment` is Stringable) and
     * parameters are excluded: the query builder would put them in the SQL as they are.
     */
    private static function isMatchValue(mixed $value): bool
    {
        if ($value === null || is_scalar($value)) {
            return true;
        }
        if ($value instanceof FragmentInterface || $value instanceof ParameterInterface) {
            return false;
        }
        return $value instanceof \DateTimeInterface || $value instanceof \UnitEnum || $value instanceof \Stringable;
    }

    private static function unknownKey(string $role, int|string $key, string $kind): string
    {
        return 'firstOrCreate, createOrFirst and updateOrCreate take entity field names: '
            . self::quoteKey($key) . " is not a {$kind} of {$role}.";
    }

    /** The key JSON-quoted (no markup, no raw newline) and cut at 64 bytes; values are never echoed. */
    private static function quoteKey(int|string $key): string
    {
        $name = is_string($key) && strlen($key) > 64 ? substr($key, 0, 64) . '...' : $key;
        return (string) json_encode($name, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP);
    }

    /** @param array<string, mixed> $values */
    private function matches(object $entity, array $values): bool
    {
        $current = $this->orm()->getMapper($entity)->extract($entity);
        foreach ($values as $field => $value) {
            if (!array_key_exists($field, $current) || $current[$field] != $value) {
                return false;
            }
        }
        return true;
    }

    private static function violatesConstraint(\Throwable $error): bool
    {
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \Arcano\Database\Exception\StatementException\ConstrainException) {
                return true;
            }
        }
        return false;
    }

    public function transaction(callable $operation): mixed
    {
        return $this->database()->transaction(static fn (): mixed => $operation());
    }

    /**
     * Gives every query of the role a scope (`select()`, `repository()` and the relations that
     * load the role) and, optionally, a mapper (which must extend the role's current mapper).
     * pushinbr/nimbus-tenancy protects tenant roles through it (`ArcanoTenancy::protect()`);
     * soft deletes or row-level rules can use it the same way.
     *
     * @param class-string<Mapper>|null $mapper
     */
    public function scopeRole(string $role, ScopeInterface $scope, ?string $mapper = null): void
    {
        if (!$this->schema instanceof Schema) {
            throw new \LogicException('Role scopes require an Arcano\\ORM\\Schema.');
        }
        $schema = $this->schema->toArray();
        $resolved = $this->schema->resolveAlias($role) ?? $role;
        if (!isset($schema[$resolved])) {
            throw new \InvalidArgumentException("{$role} is not an Arcano role.");
        }
        if ($mapper !== null) {
            $current = $schema[$resolved][SchemaInterface::MAPPER] ?? Mapper::class;
            if ($current !== Mapper::class && $current !== $mapper && !(is_string($current) && is_subclass_of($current, $mapper))) {
                throw new \LogicException("The {$role} mapper must extend {$mapper}.");
            }
            if ($current === Mapper::class) {
                $schema[$resolved][SchemaInterface::MAPPER] = $mapper;
            }
        }
        $schema[$resolved][SchemaInterface::SCOPE] = $scope;
        $this->schema = new Schema($schema);

        // ORMs built with the previous schema are dropped.
        $this->orms = new \WeakMap();
        $this->selects = new \WeakMap();
    }

    /** The application container the manager was built with, if any. */
    public function container(): ?Container
    {
        return $this->container;
    }

    public function releaseCurrentRequest(): void
    {
        $manager = $this->databases->current();
        if ($manager !== null && isset($this->orms[$manager])) {
            $this->orms[$manager]->getHeap()->clean();
        }
        $this->databases->releaseCurrent();
    }
}
