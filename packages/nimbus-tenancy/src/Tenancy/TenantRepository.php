<?php

declare(strict_types=1);

namespace Nimbus\Tenancy;

/**
 * Finds a tenant by the key a resolver read from the request: a subdomain
 * label, a header value or the key a principal maps to. The application
 * implements it, over Arcano or a fixed list.
 */
interface TenantRepository
{
    public function findByIdentifier(string $identifier): ?Tenant;
}
