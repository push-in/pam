<?php

declare(strict_types=1);

namespace Nimbus\Tenancy;

use Pam\Http\Request;

/**
 * The tenant a request names in a header (`X-Tenant: acme`), only when
 * `$membership($tenant, $request)` confirms the caller belongs to it: a
 * client can send any header, so the check is required. Without membership
 * the request has no tenant, and `ResolveTenantMiddleware` answers 404.
 *
 * Run it after the authentication middleware when the membership check
 * needs the principal.
 */
final readonly class HeaderTenantResolver implements TenantResolver
{
    /** Longer values are not tenant keys; they never reach the repository. */
    private const int MAX_LENGTH = 255;

    /** @param \Closure(Tenant, Request): bool $membership */
    public function __construct(
        private TenantRepository $tenants,
        private \Closure $membership,
        private string $header = 'X-Tenant',
    ) {
        if (trim($header) === '') {
            throw new \InvalidArgumentException('HeaderTenantResolver needs a header name.');
        }
    }

    public function resolve(Request $request): ?Tenant
    {
        $value = trim($request->getHeader($this->header) ?? '');
        // Several header fields arrive joined with ", ": no single tenant.
        if ($value === '' || strlen($value) > self::MAX_LENGTH || str_contains($value, ',')) {
            return null;
        }
        $tenant = $this->tenants->findByIdentifier($value);
        if ($tenant === null || ($this->membership)($tenant, $request) !== true) {
            return null;
        }
        return $tenant;
    }
}
