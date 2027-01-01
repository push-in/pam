<?php

declare(strict_types=1);

namespace Nimbus\Search;

use Arcano\ORM\ORMInterface;
use Arcano\ORM\SchemaInterface;

/**
 * The search index of one {@see Searchable} entity class: its name, the searched and
 * filterable fields, the Arcano role and primary key, and the document of an entity.
 */
final readonly class SearchIndex
{
    /**
     * @param class-string $class
     * @param non-empty-string $role
     * @param non-empty-string $name
     * @param list<non-empty-string> $fields
     * @param list<non-empty-string> $filterable
     * @param non-empty-string $primaryKey entity field of the primary key
     */
    private function __construct(
        public string $class,
        public string $role,
        public string $name,
        public array $fields,
        public array $filterable,
        public string $primaryKey,
    ) {
    }

    /** The index of `$class`, or null when the class has no #[Searchable]. */
    public static function of(string $class, ORMInterface $orm): ?self
    {
        if (!class_exists($class)) {
            return null;
        }
        $attributes = (new \ReflectionClass($class))->getAttributes(Searchable::class);
        if ($attributes === []) {
            return null;
        }
        $searchable = $attributes[0]->newInstance();
        $role = $orm->resolveRole($class);
        $primaryKey = $orm->getSchema()->define($role, SchemaInterface::PRIMARY_KEY);
        if (\is_array($primaryKey)) {
            if (\count($primaryKey) !== 1) {
                throw new \LogicException("{$class} has a composite primary key, which a search index cannot hold.");
            }
            $primaryKey = $primaryKey[array_key_first($primaryKey)];
        }
        if (!\is_string($primaryKey) || $primaryKey === '') {
            throw new \LogicException("{$class} has no primary key.");
        }

        return new self($class, $role, $searchable->index, $searchable->fields, $searchable->filterable, $primaryKey);
    }

    /** The primary key of `$entity`, or null before it is stored. */
    public function idOf(object $entity, ORMInterface $orm): int|string|null
    {
        $value = $orm->getMapper($entity)->fetchFields($entity)[$this->primaryKey] ?? null;

        return \is_int($value) || (\is_string($value) && $value !== '') ? $value : null;
    }

    /**
     * The document of a stored entity: `id`, the searched and the filterable fields, or what
     * {@see SearchDocument::toSearchDocument()} returns.
     *
     * @return array<string, mixed>
     */
    public function documentOf(object $entity, ORMInterface $orm): array
    {
        $id = $this->idOf($entity, $orm);
        if ($id === null) {
            throw new \LogicException("A {$this->class} without a primary key cannot be indexed.");
        }
        if ($entity instanceof SearchDocument) {
            return ['id' => $id, ...array_diff_key($entity->toSearchDocument(), ['id' => true])];
        }
        $values = $orm->getMapper($entity)->fetchFields($entity);
        $document = ['id' => $id];
        foreach ([...$this->fields, ...$this->filterable] as $field) {
            $document[$field] = self::value($values[$field] ?? null);
        }

        return $document;
    }

    /** A field value as a JSON scalar: dates in RFC 3339, enums by value, objects as text. */
    private static function value(mixed $value): mixed
    {
        return match (true) {
            $value === null, \is_scalar($value) => $value,
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::RFC3339),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \UnitEnum => $value->name,
            $value instanceof \Stringable => (string) $value,
            default => null,
        };
    }
}
