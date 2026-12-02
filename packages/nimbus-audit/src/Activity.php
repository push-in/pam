<?php

declare(strict_types=1);

namespace Nimbus\Audit;

/** One `activity_log` row. */
final readonly class Activity
{
    /** @param array<string, mixed> $properties */
    public function __construct(
        public int $id,
        public string $logName,
        public ?string $event,
        public string $description,
        public ?string $subjectType,
        public ?string $subjectId,
        public ?string $causer,
        public array $properties,
        public ?string $ipAddress,
        public ?string $userAgent,
        public int $createdAt,
    ) {
    }

    /** @return array<string, mixed> The values before an update or deletion. */
    public function old(): array
    {
        $old = $this->properties['old'] ?? [];
        return is_array($old) ? self::keyed($old) : [];
    }

    /** @return array<string, mixed> The values after a creation or update. */
    public function attributes(): array
    {
        $attributes = $this->properties['attributes'] ?? [];
        return is_array($attributes) ? self::keyed($attributes) : [];
    }

    /**
     * @param array<mixed> $values
     * @return array<string, mixed>
     */
    private static function keyed(array $values): array
    {
        $keyed = [];
        foreach ($values as $key => $value) {
            $keyed[(string) $key] = $value;
        }
        return $keyed;
    }
}
