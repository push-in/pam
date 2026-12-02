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
}
