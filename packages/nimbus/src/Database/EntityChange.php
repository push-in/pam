<?php

declare(strict_types=1);

namespace Nimbus\Database;

/**
 * One entity written by a unit of work: its Arcano role, the field values loaded before the
 * write (empty when created) and after it (empty when deleted). Values are the entity's
 * column fields as the mapper extracts them.
 */
final readonly class EntityChange
{
    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public function __construct(
        public EntityChangeType $type,
        public string $role,
        public object $entity,
        public array $before,
        public array $after,
    ) {
    }

    /**
     * The fields whose value changed, compared loosely after normalizing dates and
     * stringable objects (an updated entity with no changed field has none).
     *
     * @return list<string>
     */
    public function changedFields(): array
    {
        $fields = [];
        foreach (array_unique([...array_keys($this->before), ...array_keys($this->after)]) as $field) {
            $old = self::normalize($this->before[$field] ?? null);
            $new = self::normalize($this->after[$field] ?? null);
            if ($old !== $new) {
                $fields[] = (string) $field;
            }
        }
        return $fields;
    }

    /** A scalar or array form of a field value, for comparison and serialization. */
    public static function normalize(mixed $value): mixed
    {
        return match (true) {
            $value === null, is_string($value), is_bool($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::RFC3339_EXTENDED),
            $value instanceof \BackedEnum => (string) $value->value,
            $value instanceof \UnitEnum => $value->name,
            $value instanceof \Stringable => (string) $value,
            $value instanceof \JsonSerializable => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            is_array($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            default => get_debug_type($value),
        };
    }
}
