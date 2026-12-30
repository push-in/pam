<?php

declare(strict_types=1);

namespace Nimbus\Tenancy;

use Nimbus\Cache\Repository;
use Nimbus\Cache\Store;
use Nimbus\Container\Container;

/**
 * The cache of the current tenant, for services to type-hint: a Repository over a
 * {@see TenantCacheStore} of `$store`. Bind it next to the central Repository instead of
 * replacing it: the rate limiter and any code that runs before the tenant is resolved
 * (login throttles, health checks) use the Repository binding, and the tenant store
 * throws without a TenantContext.
 */
final class TenantCache extends Repository
{
    public function __construct(Store $store, Container $container)
    {
        parent::__construct(new TenantCacheStore($store, $container));
    }
}
