<?php

declare(strict_types=1);

namespace Nimbus\Tests\Tenancy;

use Nimbus\Auth\AuthContext;
use Nimbus\Auth\Principal;
use Nimbus\Auth\TokenPrincipal;
use Nimbus\Container\Container;
use Nimbus\Tenancy\ChainTenantResolver;
use Nimbus\Tenancy\HeaderTenantResolver;
use Nimbus\Tenancy\MemberTenantResolver;
use Nimbus\Tenancy\PrincipalTenantResolver;
use Nimbus\Tenancy\SubdomainTenantResolver;
use Nimbus\Tenancy\Tenant;
use Nimbus\Tenancy\TenantRepository;
use Nimbus\Tenancy\TenantResolver;
use Pam\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SubdomainTenantResolver::class)]
#[CoversClass(HeaderTenantResolver::class)]
#[CoversClass(PrincipalTenantResolver::class)]
#[CoversClass(ChainTenantResolver::class)]
#[CoversClass(MemberTenantResolver::class)]
final class TenantResolversTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function hosts(): iterable
    {
        yield 'a subdomain of the base domain' => ['acme.app.example', 'acme'];
        yield 'with a port' => ['acme.app.example:8443', 'acme'];
        yield 'any case, final dot' => ['ACME.App.Example.', 'acme'];
        yield 'a subdomain of the longer base domain' => ['acme.eu.app.example', 'acme'];
        yield 'the longer base domain itself is a subdomain of the shorter' => ['eu.app.example', 'eu'];
        yield 'a host outside the base domains' => ['evil.com', null];
        yield 'a host that ends with the base domain name' => ['acme.evilapp.example', null];
        yield 'the base domain attached to another domain' => ['acme.app.example.evil.com', null];
        yield 'the base domain itself' => ['app.example', null];
        yield 'two labels left of the base domain' => ['a.b.app.example', null];
        yield 'an empty label' => ['.app.example', null];
        yield 'a label that starts with a hyphen' => ['-acme.app.example', null];
        yield 'a label longer than 63 characters' => [str_repeat('a', 64) . '.app.example', null];
        yield 'an underscore' => ['ac_me.app.example', null];
        yield 'a port that is not a number' => ['acme.app.example:x', null];
        yield 'an IPv6 literal' => ['[::1]:8080', null];
        yield 'two Host fields' => ['acme.app.example, other.app.example', null];
        yield 'no Host' => ['', null];
    }

    #[DataProvider('hosts')]
    public function testTheSubdomainResolverTakesOneLabelLeftOfABaseDomain(string $host, ?string $expected): void
    {
        $tenants = new FixedTenants(['acme', 'eu', str_repeat('a', 64)]);
        $resolver = new SubdomainTenantResolver($tenants, ['app.example', 'eu.app.example']);

        $tenant = $resolver->resolve(self::request($host === '' ? [] : ['host' => $host]));

        self::assertSame($expected, $tenant?->identifier());
        self::assertSame($expected === null ? [] : [$expected], $tenants->lookups);
    }

    public function testTheSubdomainResolverFindsNoTenantForAnUnknownLabel(): void
    {
        $resolver = new SubdomainTenantResolver(new FixedTenants(['acme']), ['app.example']);

        self::assertNull($resolver->resolve(self::request(['host' => 'globex.app.example'])));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function invalidBaseDomains(): iterable
    {
        yield 'none' => [[]];
        yield 'empty' => [['']];
        yield 'with a port' => [['app.example:80']];
        yield 'with a scheme' => [['https://app.example']];
        yield 'with a wildcard' => [['*.app.example']];
    }

    /** @param list<string> $domains */
    #[DataProvider('invalidBaseDomains')]
    public function testTheSubdomainResolverRefusesAnInvalidBaseDomain(array $domains): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SubdomainTenantResolver(new FixedTenants([]), $domains);
    }

    public function testTheHeaderResolverReturnsTheTenantOnlyForAMember(): void
    {
        $tenants = new FixedTenants(['acme', 'globex']);
        $resolver = new HeaderTenantResolver(
            $tenants,
            static fn (Tenant $tenant, Request $request): bool => $tenant->identifier() === $request->getHeader('x-member-of'),
        );

        self::assertSame('acme', $resolver->resolve(self::request(['x-tenant' => 'acme', 'x-member-of' => 'acme']))?->identifier());
        self::assertNull($resolver->resolve(self::request(['x-tenant' => 'globex', 'x-member-of' => 'acme'])), 'not a member');
        self::assertNull($resolver->resolve(self::request(['x-tenant' => 'initech', 'x-member-of' => 'initech'])), 'unknown tenant');
        self::assertNull($resolver->resolve(self::request(['x-member-of' => 'acme'])), 'no header');
        self::assertNull($resolver->resolve(self::request(['x-tenant' => '  ', 'x-member-of' => 'acme'])), 'blank header');
        self::assertSame(['acme', 'globex', 'initech'], $tenants->lookups);
    }

    public function testTheHeaderResolverDoesNotLookUpSeveralOrOverlongValues(): void
    {
        $tenants = new FixedTenants(['acme']);
        $resolver = new HeaderTenantResolver($tenants, static fn (): bool => true, 'X-Company');

        self::assertSame('acme', $resolver->resolve(self::request(['x-company' => ' acme ']))?->identifier());
        self::assertNull($resolver->resolve(self::request(['x-company' => ['acme', 'globex']])));
        self::assertNull($resolver->resolve(self::request(['x-company' => str_repeat('a', 256)])));
        self::assertNull($resolver->resolve(self::request(['x-tenant' => 'acme'])), 'the configured header only');
        self::assertSame(['acme'], $tenants->lookups);
    }

    public function testTheHeaderResolverTreatsAnythingButTrueAsNotAMember(): void
    {
        $resolver = new HeaderTenantResolver(new FixedTenants(['acme']), static fn (): mixed => 1);

        self::assertNull($resolver->resolve(self::request(['x-tenant' => 'acme'])));
    }

    public function testThePrincipalResolverMapsTheAuthenticatedPrincipal(): void
    {
        $container = new Container();
        $tenants = new FixedTenants(['acme']);
        $resolver = new PrincipalTenantResolver(
            $tenants,
            $container,
            static fn (Principal $principal): ?string => ['user-1' => 'acme', 'user-2' => 'globex'][$principal->identifier()] ?? null,
        );

        $container->beginScope();
        try {
            self::assertNull($resolver->resolve(self::request()), 'no principal');
            $container->scopedInstance(AuthContext::class, new AuthContext(new TokenPrincipal('user-1', ['*'], 'token-1')));
            self::assertSame('acme', $resolver->resolve(self::request())?->identifier());
        } finally {
            $container->endScope();
        }
        $container->beginScope();
        try {
            $container->scopedInstance(AuthContext::class, new AuthContext(new TokenPrincipal('user-2', ['*'], 'token-2')));
            self::assertNull($resolver->resolve(self::request()), 'a key the repository does not know');
            $container->endScope();
            $container->beginScope();
            $container->scopedInstance(AuthContext::class, new AuthContext(new TokenPrincipal('user-3', ['*'], 'token-3')));
            self::assertNull($resolver->resolve(self::request()), 'a principal without a tenant');
        } finally {
            $container->endScope();
        }
        self::assertNull($resolver->resolve(self::request()), 'outside a request scope');
        self::assertSame(['acme', 'globex'], $tenants->lookups);
    }

    public function testThePrincipalResolverDoesNotLookUpAnEmptyKey(): void
    {
        $container = new Container();
        $tenants = new FixedTenants(['']);
        $resolver = new PrincipalTenantResolver($tenants, $container, static fn (Principal $principal): ?string => '');

        $container->beginScope();
        try {
            $container->scopedInstance(AuthContext::class, new AuthContext(new TokenPrincipal('user-1', ['*'], 'token-1')));
            self::assertNull($resolver->resolve(self::request()));
        } finally {
            $container->endScope();
        }
        self::assertSame([], $tenants->lookups);
    }

    public function testTheChainReturnsTheFirstTenantFound(): void
    {
        $calls = [];
        $resolver = static function (string $name, ?string $identifier) use (&$calls): TenantResolver {
            return new class ($name, $identifier, $calls) implements TenantResolver {
                /** @param list<string> $calls */
                public function __construct(private string $name, private ?string $identifier, private array &$calls)
                {
                }

                public function resolve(Request $request): ?Tenant
                {
                    $this->calls[] = $this->name;
                    return $this->identifier === null ? null : new FixedTenant($this->identifier);
                }
            };
        };

        $chain = new ChainTenantResolver($resolver('header', null), $resolver('subdomain', 'acme'), $resolver('principal', 'globex'));
        self::assertSame('acme', $chain->resolve(self::request())?->identifier());
        self::assertSame(['header', 'subdomain'], $calls);

        $calls = [];
        self::assertNull((new ChainTenantResolver($resolver('header', null), $resolver('subdomain', null)))->resolve(self::request()));
        self::assertSame(['header', 'subdomain'], $calls);
    }

    public function testTheChainNeedsAResolver(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ChainTenantResolver();
    }

    public function testTheMemberResolverKeepsTheTenantOnlyForAMember(): void
    {
        $member = static fn (Tenant $tenant, Request $request): bool => $tenant->identifier() === $request->getHeader('x-member-of');
        $resolver = new MemberTenantResolver(new SubdomainTenantResolver(new FixedTenants(['acme', 'globex']), ['app.example']), $member);

        self::assertSame('acme', $resolver->resolve(self::request(['host' => 'acme.app.example', 'x-member-of' => 'acme']))?->identifier());
        // A member of acme picks another tenant by changing the host.
        self::assertNull($resolver->resolve(self::request(['host' => 'globex.app.example', 'x-member-of' => 'acme'])));
        self::assertNull($resolver->resolve(self::request(['host' => 'globex.app.example'])));
    }

    public function testTheMemberResolverDoesNotAskWithoutATenant(): void
    {
        $asked = 0;
        $resolver = new MemberTenantResolver(
            new SubdomainTenantResolver(new FixedTenants(['acme']), ['app.example']),
            static function () use (&$asked): bool {
                ++$asked;
                return true;
            },
        );

        self::assertNull($resolver->resolve(self::request(['host' => 'evil.com'])));
        self::assertNull($resolver->resolve(self::request(['host' => 'globex.app.example'])));
        self::assertSame(0, $asked);
    }

    public function testTheMemberResolverTreatsAnythingButTrueAsNotAMember(): void
    {
        $resolver = new MemberTenantResolver(
            new SubdomainTenantResolver(new FixedTenants(['acme']), ['app.example']),
            static fn (): mixed => 1,
        );
        self::assertNull($resolver->resolve(self::request(['host' => 'acme.app.example'])));
    }

    public function testTheMemberResolverChecksWhicheverResolverOfAChainFoundTheTenant(): void
    {
        $tenants = new FixedTenants(['acme', 'globex']);
        $member = static fn (Tenant $tenant, Request $request): bool => $tenant->identifier() === $request->getHeader('x-member-of');
        $resolver = new MemberTenantResolver(new ChainTenantResolver(
            new HeaderTenantResolver($tenants, $member),
            new SubdomainTenantResolver($tenants, ['app.example']),
        ), $member);

        // The header check fails and the chain falls to the host: still not a member.
        self::assertNull($resolver->resolve(self::request(['host' => 'globex.app.example', 'x-tenant' => 'globex', 'x-member-of' => 'acme'])));
        self::assertSame('globex', $resolver->resolve(self::request(['host' => 'globex.app.example', 'x-member-of' => 'globex']))?->identifier());
        self::assertSame('globex', $resolver->resolve(self::request(['host' => 'acme.app.example', 'x-tenant' => 'globex', 'x-member-of' => 'globex']))?->identifier());
    }

    /** @param array<string, string|list<string>> $headers */
    private static function request(array $headers = []): Request
    {
        return new Request('GET', '/projects', [], array_map(static fn (string|array $value): array => (array) $value, $headers), '');
    }
}

/** A repository over fixed keys that records each lookup. */
final class FixedTenants implements TenantRepository
{
    /** @var list<string> */
    public array $lookups = [];

    /** @param list<string> $identifiers */
    public function __construct(private readonly array $identifiers)
    {
    }

    public function findByIdentifier(string $identifier): ?Tenant
    {
        $this->lookups[] = $identifier;
        return in_array($identifier, $this->identifiers, true) ? new FixedTenant($identifier) : null;
    }
}

final readonly class FixedTenant implements Tenant
{
    public function __construct(private string $identifier)
    {
    }

    public function identifier(): string
    {
        return $this->identifier;
    }
}
