<?php

declare(strict_types=1);

namespace Nimbus\Tenancy;

use Nimbus\Auth\AuthContext;
use Nimbus\Container\Container;
use Pam\Http\Request;

/**
 * The tenant of the authenticated principal: `$tenantOf($principal)` gives
 * the key the repository finds it by (a column of the user, a value the
 * application issued with the token). Without a principal in the request
 * scope, or without a key, the request has no tenant.
 *
 * Run it after the authentication middleware, which puts the principal in
 * the request scope.
 */
final readonly class PrincipalTenantResolver implements TenantResolver
{
    /** @param \Closure(\Nimbus\Auth\Principal): ?string $tenantOf */
    public function __construct(
        private TenantRepository $tenants,
        private Container $container,
        private \Closure $tenantOf,
    ) {
    }

    public function resolve(Request $request): ?Tenant
    {
        $auth = $this->container->scopedValue(AuthContext::class);
        if (!$auth instanceof AuthContext) {
            return null;
        }
        $key = ($this->tenantOf)($auth->principal);
        return $key === null || $key === '' ? null : $this->tenants->findByIdentifier($key);
    }
}
