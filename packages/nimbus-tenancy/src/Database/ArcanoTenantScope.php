<?php

declare(strict_types=1);

namespace Nimbus\Database;

use Arcano\ORM\Heap\State;
use Arcano\ORM\Select\QueryBuilder;
use Arcano\ORM\Select\RequiredScopeInterface;
use Nimbus\Container\Container;
use Nimbus\Tenancy\TenantContext;

/**
 * Arcano scope of a tenant-protected role, see {@see \Nimbus\Tenancy\ArcanoTenancy::protect()}.
 *
 * A required scope: a scope given to a query (`select()->scope(...)`, the `scope` option of
 * `load()`) adds to it instead of replacing it, and only `Select::withoutRequiredScope()`
 * lifts it.
 */
final readonly class ArcanoTenantScope implements RequiredScopeInterface
{
    public function __construct(
        private Container $container,
        private string $column = 'tenant_id',
    ) {
        if ($column === '') {
            throw new \InvalidArgumentException('The tenant column cannot be empty.');
        }
    }

    /** The tenant column, as given to {@see \Nimbus\Tenancy\ArcanoTenancy::protect()}. */
    public function column(): string
    {
        return $this->column;
    }

    public function apply(QueryBuilder $query): void
    {
        $query->where($this->column, $this->tenant());
    }

    /**
     * Stamps the current tenant on the data of a new entity. `$field` is the entity field
     * mapped to the tenant column (the column name when omitted).
     */
    public function assign(State $state, ?string $field = null): void
    {
        $field ??= $this->column;
        $tenant = $this->tenant();
        $current = $state->getData()[$field] ?? null;
        if ($current !== null && self::key($current) !== $tenant) {
            throw new \LogicException('A tenant-protected entity cannot be assigned to another tenant.');
        }
        $state->register($field, $tenant);
    }

    /**
     * Checks an entity loaded from the database before it is updated or deleted: its stored
     * tenant key must be the current tenant. Returns that key, which also scopes the statement.
     */
    public function owned(mixed $stored): int|string|\Stringable
    {
        $tenant = $this->tenant();
        if ((!is_string($stored) && !is_int($stored) && !$stored instanceof \Stringable) || (string) $stored !== $tenant) {
            throw new \LogicException('A tenant-protected entity of another tenant cannot be changed or deleted.');
        }
        return $stored;
    }

    /** Refuses an update that moves an entity to another tenant (or to none). */
    public function keep(mixed $current): void
    {
        $tenant = $this->tenant();
        if ((!is_string($current) && !is_int($current) && !$current instanceof \Stringable) || (string) $current !== $tenant) {
            throw new \LogicException('A tenant-protected entity cannot be moved to another tenant.');
        }
    }

    private function tenant(): string
    {
        $context = $this->container->scopedValue(TenantContext::class);
        if (!$context instanceof TenantContext) {
            throw new \LogicException('A tenant-protected Arcano operation requires an active TenantContext.');
        }
        return $context->tenant->identifier();
    }

    private static function key(mixed $value): string
    {
        if (!is_string($value) && !is_int($value) && !$value instanceof \Stringable) {
            throw new \LogicException('The existing tenant key must be string-compatible.');
        }
        return (string) $value;
    }
}
