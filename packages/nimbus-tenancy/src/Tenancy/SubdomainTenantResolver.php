<?php

declare(strict_types=1);

namespace Nimbus\Tenancy;

use Pam\Http\Request;

/**
 * The tenant of `acme.app.example` with `app.example` as a base domain: the
 * one label left of a configured base domain. A host outside the base
 * domains, the base domain itself and a deeper name (`a.b.app.example`)
 * resolve to no tenant; the resolver never guesses from an arbitrary host.
 *
 * Behind a proxy, the host is the `Host` header PAM hands the request.
 */
final readonly class SubdomainTenantResolver implements TenantResolver
{
    /** @var list<string> */
    private array $baseDomains;

    /** @param list<string> $baseDomains such as `['app.example']` */
    public function __construct(private TenantRepository $tenants, array $baseDomains)
    {
        $normalized = [];
        foreach ($baseDomains as $domain) {
            $domain = strtolower(trim($domain, " \t."));
            if ($domain === '' || !self::isHostName($domain)) {
                throw new \InvalidArgumentException('A base domain must be a host name, such as "app.example".');
            }
            $normalized[] = $domain;
        }
        if ($normalized === []) {
            throw new \InvalidArgumentException('SubdomainTenantResolver needs at least one base domain.');
        }
        // The longest first: with app.example and eu.app.example, acme.eu.app.example is acme.
        usort($normalized, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $this->baseDomains = $normalized;
    }

    public function resolve(Request $request): ?Tenant
    {
        $label = $this->label($request->getHeader('host') ?? '');
        return $label === null ? null : $this->tenants->findByIdentifier($label);
    }

    private function label(string $host): ?string
    {
        $host = strtolower($host);
        $port = strrpos($host, ':');
        if ($port !== false) {
            if (!ctype_digit(substr($host, $port + 1))) {
                return null;
            }
            $host = substr($host, 0, $port);
        }
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }
        foreach ($this->baseDomains as $domain) {
            if (!str_ends_with($host, '.' . $domain)) {
                continue;
            }
            $label = substr($host, 0, -strlen($domain) - 1);
            return self::isLabel($label) ? $label : null;
        }
        return null;
    }

    private static function isLabel(string $label): bool
    {
        return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $label) === 1;
    }

    private static function isHostName(string $host): bool
    {
        foreach (explode('.', $host) as $label) {
            if (!self::isLabel($label)) {
                return false;
            }
        }
        return true;
    }
}
