<?php

declare(strict_types=1);

namespace Nimbus\Tests\Http;

use Nimbus\Http\ClientIpResolver;
use Pam\Http\Request;
use PHPUnit\Framework\TestCase;

final class ClientIpResolverTest extends TestCase
{
    private mixed $remote = null;

    protected function setUp(): void
    {
        $this->remote = $_SERVER['REMOTE_ADDR'] ?? null;
    }

    protected function tearDown(): void
    {
        $_SERVER['REMOTE_ADDR'] = $this->remote;
    }

    public function testTheClientIsTheRightmostUntrustedHop(): void
    {
        $resolver = new ClientIpResolver(['10.0.0.0/8']);
        // The client wrote the left entry; the proxy appended the real address.
        self::assertSame('203.0.113.9', $this->resolve($resolver, '10.0.0.1', '6.6.6.6, 203.0.113.9'));
        self::assertSame('198.51.100.4', $this->resolve($resolver, '10.0.0.1', '6.6.6.6, 198.51.100.4, 10.1.2.3'));
        self::assertSame('10.9.9.9', $this->resolve($resolver, '10.0.0.1', '10.9.9.9, 10.1.1.1'));
    }

    public function testUntrustedPeersAndInvalidEntriesCannotChooseTheAddress(): void
    {
        $resolver = new ClientIpResolver(['127.0.0.1']);
        self::assertSame('203.0.113.7', $this->resolve($resolver, '203.0.113.7', '1.2.3.4'));
        self::assertSame('127.0.0.1', $this->resolve($resolver, '127.0.0.1', '1.2.3.4, unknown'));
        self::assertSame('127.0.0.1', $this->resolve($resolver, '127.0.0.1', '<script>'));
        self::assertSame('192.0.2.1', $this->resolve($resolver, '127.0.0.1', '192.0.2.1'));
    }

    public function testMatchesIpv6RangesAndRejectsInvalidRanges(): void
    {
        $resolver = new ClientIpResolver(['fd00::/8']);
        self::assertSame('2001:db8::1', $this->resolve($resolver, 'fd12::1', '2001:db8::1'));

        $this->expectException(\InvalidArgumentException::class);
        new ClientIpResolver(['10.0.0.0/33']);
    }

    public function testRateLimitKeysGroupAnIpv6ClientByItsSlash56(): void
    {
        $resolver = new ClientIpResolver();

        self::assertSame('2001:db8:ab:cd00::/56', $this->key($resolver, '2001:db8:ab:cd00::1'));
        self::assertSame('2001:db8:ab:cd00::/56', $this->key($resolver, '2001:db8:ab:cdff:ffff:ffff:ffff:ffff'));
        self::assertSame('2001:db8:ab:cd00::/56', $this->key($resolver, '2001:DB8:00AB:CD12:0000::0001'), 'Any spelling, one key.');
        self::assertSame('2001:db8:ab:ce00::/56', $this->key($resolver, '2001:db8:ab:ce00::1'), 'The next /56 is another client.');
        self::assertSame('2001:db8::/56', $this->key($resolver, '2001:db8::203.0.113.9'), 'A dotted tail is still IPv6.');
    }

    public function testRateLimitKeysKeepEveryIpv4ClientApart(): void
    {
        $resolver = new ClientIpResolver();

        self::assertSame('203.0.113.9', $this->key($resolver, '203.0.113.9'));
        self::assertSame('203.0.113.10', $this->key($resolver, '203.0.113.10'));
        // An IPv4 client seen through an IPv6 socket, proxy or translator is that IPv4 client,
        // never part of the ::/56 or 64:ff9b::/56 that the bits would otherwise fall in.
        self::assertSame('203.0.113.9', $this->key($resolver, '::ffff:203.0.113.9'));
        self::assertSame('203.0.113.9', $this->key($resolver, '::ffff:cb00:7109'));
        self::assertSame('203.0.113.10', $this->key($resolver, '::FFFF:203.0.113.10'));
        self::assertSame('203.0.113.9', $this->key($resolver, '64:ff9b::203.0.113.9'));
        self::assertSame('198.51.100.7', $this->key(new ClientIpResolver(ipv6Prefix: 128), '::ffff:198.51.100.7'));
    }

    public function testTheIpv6PrefixIsAnOption(): void
    {
        self::assertSame('2001:db8:ab:cd12::/64', $this->key(new ClientIpResolver(ipv6Prefix: 64), '2001:db8:ab:cd12:3456::1'));
        self::assertSame('2001:db8:ab:cd10::/60', $this->key(new ClientIpResolver(ipv6Prefix: 60), '2001:db8:ab:cd1f::1'));
        self::assertSame('2001:db8:ab::/48', $this->key(new ClientIpResolver(ipv6Prefix: 48), '2001:db8:ab:cd12::1'));
        self::assertSame('2001:db8::7', $this->key(new ClientIpResolver(ipv6Prefix: 128), '2001:0db8::0007'));

        foreach ([31, 129] as $prefix) {
            try {
                new ClientIpResolver(ipv6Prefix: $prefix);
                self::fail("A /{$prefix} prefix was accepted.");
            } catch (\InvalidArgumentException $invalid) {
                self::assertStringContainsString('32 to 128', $invalid->getMessage());
            }
        }
    }

    public function testRateLimitKeysAreTakenFromTheResolvedClient(): void
    {
        $resolver = new ClientIpResolver(['10.0.0.0/8']);

        self::assertSame('2001:db8:1::/56', $this->key($resolver, '10.0.0.1', '6.6.6.6, 2001:db8:1:2::9'));
        self::assertSame('203.0.113.7', $this->key($resolver, '203.0.113.7', '2001:db8:1:2::9'), 'An untrusted peer cannot pick its key.');

        unset($_SERVER['REMOTE_ADDR']);
        self::assertSame('unknown', $resolver->rateLimitKey(new Request('GET', '/', [], [], '')));
    }

    private function resolve(ClientIpResolver $resolver, string $peer, string $forwarded): string
    {
        $_SERVER['REMOTE_ADDR'] = $peer;
        return $resolver->resolve(new Request('GET', '/', [], ['x-forwarded-for' => [$forwarded]], ''));
    }

    private function key(ClientIpResolver $resolver, string $peer, ?string $forwarded = null): string
    {
        $_SERVER['REMOTE_ADDR'] = $peer;
        $headers = $forwarded === null ? [] : ['x-forwarded-for' => [$forwarded]];
        return $resolver->rateLimitKey(new Request('GET', '/', [], $headers, ''));
    }
}
