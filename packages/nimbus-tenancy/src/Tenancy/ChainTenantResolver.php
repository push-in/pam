<?php

declare(strict_types=1);

namespace Nimbus\Tenancy;

use Pam\Http\Request;

/** Asks each resolver in order; the first tenant found wins. */
final readonly class ChainTenantResolver implements TenantResolver
{
    /** @var list<TenantResolver> */
    private array $resolvers;

    public function __construct(TenantResolver ...$resolvers)
    {
        if ($resolvers === []) {
            throw new \InvalidArgumentException('ChainTenantResolver needs at least one resolver.');
        }
        $this->resolvers = array_values($resolvers);
    }

    public function resolve(Request $request): ?Tenant
    {
        foreach ($this->resolvers as $resolver) {
            $tenant = $resolver->resolve($request);
            if ($tenant !== null) {
                return $tenant;
            }
        }
        return null;
    }
}
