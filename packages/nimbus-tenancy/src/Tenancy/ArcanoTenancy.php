<?php

declare(strict_types=1);

namespace Nimbus\Tenancy;

use Nimbus\Database\ArcanoManager;
use Nimbus\Database\ArcanoTenantMapper;
use Nimbus\Database\ArcanoTenantScope;

/**
 * Tenant protection of Arcano roles (replaces `ArcanoManager::protectTenant()` of Nimbus 0.7).
 */
final class ArcanoTenancy
{
    private function __construct()
    {
    }

    /**
     * Limits every select of the role to the current tenant and stamps the tenant on new
     * entities. Reads and writes fail without an active TenantContext.
     */
    public static function protect(ArcanoManager $manager, string $role, string $column = 'tenant_id'): void
    {
        $container = $manager->container()
            ?? throw new \LogicException('Tenant protection requires the application container.');
        $manager->scopeRole($role, new ArcanoTenantScope($container, $column), ArcanoTenantMapper::class);
    }

    /**
     * Runs `$work` as `$tenant` outside a request (a queued job, a command): opens the
     * container scope with the tenant and empties Arcano's identity map; when `$work`
     * returns or throws, it ends the scope and empties the map again. A worker that runs
     * jobs of several tenants otherwise keeps the entities of one tenant in the map, and a
     * lazy relation of the next tenant's job resolves to them without the tenant condition.
     * Emptying it on entry also covers what a job that opened the scope by hand
     * (`beginScope()`/`endScope()`, the pattern before 0.8.3) left behind.
     *
     * Entities loaded before or inside the run, the tenant included, are detached from
     * the identity map afterwards: load again what you persist later. The connection and
     * its open transactions are kept, so a run may happen inside a transaction.
     *
     * @template T
     * @param \Closure(Tenant): T $work
     * @return T
     * @throws \LogicException when a container scope is already active (inside a request)
     */
    public static function run(ArcanoManager $manager, Tenant $tenant, \Closure $work): mixed
    {
        $container = $manager->container()
            ?? throw new \LogicException('Tenant runs require the application container.');
        $container->beginScope([Tenant::class => $tenant, TenantContext::class => new TenantContext($tenant)]);
        try {
            $manager->orm()->getHeap()->clean();
            return $work($tenant);
        } finally {
            try {
                $container->endScope();
            } finally {
                $manager->orm()->getHeap()->clean();
            }
        }
    }
}
