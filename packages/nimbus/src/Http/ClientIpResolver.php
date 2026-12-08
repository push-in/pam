<?php

declare(strict_types=1);

namespace Nimbus\Http;

use Pam\Http\Request;

/**
 * The client address of a request, behind trusted proxies.
 *
 * A proxy appends the address it received the connection from to `X-Forwarded-For`, so only
 * the right end of the header is trustworthy: the client is the first address, walking from the
 * right, that is not a trusted proxy. Entries that are not IP addresses stop the walk at the last
 * trusted hop. Under PAM the runtime already resolves `REMOTE_ADDR` this way when its
 * `trustedProxies` option (or `PAM_TRUSTED_PROXIES`) is set.
 *
 * Rate limits key a client by `rateLimitKey()` rather than by its address: one IPv6 host
 * usually holds a whole /64, and a home or a small site a /56 or a /48, so the key of an IPv6
 * client is its network of `$ipv6Prefix` bits (56 by default).
 */
final readonly class ClientIpResolver
{
    private const MAX_HOPS = 32;

    /** `::ffff:0:0/96`: an IPv4 client of a dual-stack socket or proxy (RFC 4291). */
    private const string IPV4_MAPPED = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /** `64:ff9b::/96`: an IPv4 client seen through a NAT64 or SIIT translator (RFC 6052). */
    private const string IPV4_TRANSLATED = "\0\x64\xff\x9b\0\0\0\0\0\0\0\0";

    /** @var list<array{string, int}> packed network address and prefix length */
    private array $networks;

    /**
     * @param list<string> $trustedProxies addresses or CIDR ranges (`10.0.0.0/8`, `fd00::/8`)
     * @param int $ipv6Prefix leading bits of an IPv6 address that `rateLimitKey()` keeps, 32 to 128
     */
    public function __construct(array $trustedProxies = [], private int $ipv6Prefix = 56)
    {
        if ($ipv6Prefix < 32 || $ipv6Prefix > 128) {
            throw new \InvalidArgumentException('The IPv6 rate-limit prefix must be 32 to 128 bits.');
        }
        $networks = [];
        foreach ($trustedProxies as $proxy) {
            $networks[] = self::network($proxy);
        }
        $this->networks = $networks;
    }

    public function resolve(Request $request): string
    {
        $client = is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : 'unknown';
        if ($this->networks === [] || !$this->trusts($client)) {
            return $client;
        }
        $forwarded = $request->getHeader('x-forwarded-for');
        if ($forwarded === null) {
            return $client;
        }
        $entries = array_reverse(explode(',', $forwarded));
        foreach (array_slice($entries, 0, self::MAX_HOPS) as $entry) {
            $entry = trim($entry);
            if (filter_var($entry, FILTER_VALIDATE_IP) === false) {
                return $client;
            }
            $client = $entry;
            if (!$this->trusts($client)) {
                return $client;
            }
        }
        return $client;
    }

    /**
     * The client of `resolve()` as a rate-limit key: an IPv4 address as is, an IPv6 address as
     * its network (`2001:db8:ab:cd00::/56`), or as is when `$ipv6Prefix` is 128. IPv4 addresses
     * written as IPv6 (`::ffff:192.0.2.1`, `64:ff9b::192.0.2.1`) count as the IPv4 address, so
     * they are never grouped. A value that is not an IP address (`unknown`) is returned as is.
     */
    public function rateLimitKey(Request $request): string
    {
        $client = $this->resolve($request);
        $packed = @inet_pton($client);
        if ($packed === false) {
            return $client;
        }
        if (strlen($packed) === 16
            && (str_starts_with($packed, self::IPV4_MAPPED) || str_starts_with($packed, self::IPV4_TRANSLATED))) {
            $packed = substr($packed, 12);
        }
        if (strlen($packed) === 4 || $this->ipv6Prefix === 128) {
            return (string) inet_ntop($packed);
        }
        return (string) inet_ntop(self::mask($packed, $this->ipv6Prefix)) . '/' . $this->ipv6Prefix;
    }

    /** Whether the address is one of the trusted proxies. */
    public function trusts(string $address): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return false;
        }
        foreach ($this->networks as [$network, $prefix]) {
            if (strlen($network) === strlen($packed) && self::matches($packed, $network, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private static function matches(string $address, string $network, int $prefix): bool
    {
        $bytes = intdiv($prefix, 8);
        if (strncmp($address, $network, $bytes) !== 0) {
            return false;
        }
        $bits = $prefix % 8;
        if ($bits === 0) {
            return true;
        }
        $mask = (0xff << (8 - $bits)) & 0xff;
        return (ord($address[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }

    /** The packed address with every bit after the first `$prefix` cleared. */
    private static function mask(string $address, int $prefix): string
    {
        $bytes = intdiv($prefix, 8);
        $network = substr($address, 0, $bytes);
        $bits = $prefix % 8;
        if ($bits !== 0) {
            $network .= chr(ord($address[$bytes]) & (0xff << (8 - $bits)) & 0xff);
        }
        return str_pad($network, strlen($address), "\0");
    }

    /** @return array{string, int} */
    private static function network(string $proxy): array
    {
        $parts = explode('/', trim($proxy), 2);
        $packed = @inet_pton($parts[0]);
        $width = $packed === false ? 0 : strlen($packed) * 8;
        $prefix = isset($parts[1]) && ctype_digit($parts[1]) ? (int) $parts[1] : (isset($parts[1]) ? -1 : $width);
        if ($packed === false || $prefix < 0 || $prefix > $width) {
            throw new \InvalidArgumentException(sprintf('Trusted proxy "%s" is not an IP address or CIDR range.', $proxy));
        }
        return [$packed, $prefix];
    }
}
