<?php

declare(strict_types=1);

namespace Nimbus\Tenancy;

use Pam\Http\Request;

/**
 * The tenant another resolver found, only when `$membership($tenant, $request)`
 * confirms the caller belongs to it; anything but `true` means no tenant, and
 * `ResolveTenantMiddleware` answers 404.
 *
 * A subdomain identifies a tenant but does not authorize the caller: a client
 * sends any `Host`. On authenticated routes where users can belong to more
 * than one tenant, wrap the subdomain resolver (or a chain that contains it)
 * so a member of one tenant cannot pick another by changing the host.
 */
final readonly class MemberTenantResolver implements TenantResolver
{
    /** @param \Closure(Tenant, Request): bool $membership */
    public function __construct(private TenantResolver $inner, private \Closure $membership)
    {
    }

    public function resolve(Request $request): ?Tenant
    {
        $tenant = $this->inner->resolve($request);
        if ($tenant === null || ($this->membership)($tenant, $request) !== true) {
            return null;
        }
        return $tenant;
    }
}
