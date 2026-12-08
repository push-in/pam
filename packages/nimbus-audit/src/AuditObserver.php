<?php

declare(strict_types=1);

namespace Nimbus\Audit;

use Nimbus\Database\EntityChange;
use Nimbus\Database\EntityObserver;

/**
 * Records the changes of entities that use the `Auditable` trait, registered with
 * `ArcanoManager::observe()` by `AuditServiceProvider`. A failed write is reported to the
 * error log (the entity class and the exception class, no values) and never reaches the
 * application, unless `$failOnError` is set.
 */
final class AuditObserver implements EntityObserver
{
    /** @var array<class-string, bool> */
    private static array $auditable = [];

    public function __construct(private readonly AuditLog $log, private readonly bool $failOnError = false)
    {
    }

    public function observed(EntityChange $change): void
    {
        $entity = $change->entity;
        if (!self::isAuditable($entity)) {
            return;
        }
        try {
            $this->log->recordChange(
                $change,
                self::names(method_exists($entity, 'auditExclude') ? $entity->auditExclude() : []),
                self::names(method_exists($entity, 'auditMask') ? $entity->auditMask() : []),
                method_exists($entity, 'auditLogName') && is_string($name = $entity->auditLogName()) ? $name : 'default',
            );
        } catch (\Throwable $error) {
            if ($this->failOnError) {
                throw $error;
            }
            error_log('Nimbus audit: the ' . $change->type->value . ' of ' . $entity::class
                . ' was not recorded (' . $error::class . ').');
        }
    }

    /** Whether the entity's class or a parent uses `Auditable`. */
    public static function isAuditable(object $entity): bool
    {
        return self::isAuditableClass($entity::class);
    }

    /**
     * Whether the class or a parent uses `Auditable`.
     *
     * @param class-string $class
     */
    public static function isAuditableClass(string $class): bool
    {
        if (isset(self::$auditable[$class])) {
            return self::$auditable[$class];
        }
        $uses = false;
        for ($current = $class; $current !== false; $current = get_parent_class($current)) {
            if (self::usesTrait($current)) {
                $uses = true;
                break;
            }
        }
        return self::$auditable[$class] = $uses;
    }

    /** @param class-string $class */
    private static function usesTrait(string $class): bool
    {
        $pending = array_values(class_uses($class) ?: []);
        $seen = [];
        while ($pending !== []) {
            $trait = array_pop($pending);
            if ($trait === Auditable::class) {
                return true;
            }
            if (isset($seen[$trait])) {
                continue;
            }
            $seen[$trait] = true;
            array_push($pending, ...array_values(class_uses($trait) ?: []));
        }
        return false;
    }

    /** @return list<string> */
    private static function names(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }
}
