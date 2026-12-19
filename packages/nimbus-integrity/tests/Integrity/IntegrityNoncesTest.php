<?php

declare(strict_types=1);

namespace Nimbus\Tests\Integrity;

use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Repository;
use Nimbus\Integrity\IntegrityNonces;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(IntegrityNonces::class)]
final class IntegrityNoncesTest extends TestCase
{
    private int $now = 1_800_000_000;

    private Repository $cache;

    private IntegrityNonces $nonces;

    protected function setUp(): void
    {
        $this->cache = new Repository(new MemoryStore());
        $this->nonces = new IntegrityNonces($this->cache, 300, fn (): int => $this->now);
    }

    public function testANonceIsUrlSafeRandomAndSpentOnce(): void
    {
        $nonce = $this->nonces->issue('payment');
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $nonce);
        self::assertNotSame($nonce, $this->nonces->issue('payment'));

        self::assertTrue($this->nonces->consume($nonce, 'payment'));
        self::assertFalse($this->nonces->consume($nonce, 'payment'), 'a nonce is spent once');
    }

    public function testAnExpiredNonceIsRefused(): void
    {
        $nonce = $this->nonces->issue('payment');
        $this->now += 300;
        self::assertFalse($this->nonces->consume($nonce, 'payment'));

        $fresh = $this->nonces->issue('payment');
        $this->now += 299;
        self::assertTrue($this->nonces->consume($fresh, 'payment'), 'still valid in its last second');
    }

    public function testANonceOnlyServesItsPurposeAndBinding(): void
    {
        $nonce = $this->nonces->issue('login');
        self::assertFalse($this->nonces->consume($nonce, 'payment'));
        self::assertTrue($this->nonces->consume($nonce, 'login'), 'a refused purpose does not spend it');

        $bound = $this->nonces->issue('payment', 'session:1');
        self::assertFalse($this->nonces->consume($bound, 'payment'));
        self::assertFalse($this->nonces->consume($bound, 'payment', 'session:2'));
        self::assertTrue($this->nonces->consume($bound, 'payment', 'session:1'));
    }

    public function testUnknownAndMalformedNoncesAreRefused(): void
    {
        self::assertFalse($this->nonces->consume(str_repeat('A', 43), 'payment'));
        self::assertFalse($this->nonces->consume('', 'payment'));
        self::assertFalse($this->nonces->consume('not a nonce', 'payment'));
    }

    public function testTheCacheHoldsNoUsableNonce(): void
    {
        $store = new MemoryStore();
        $nonces = new IntegrityNonces(new Repository($store), 300, fn (): int => $this->now);
        $nonce = $nonces->issue('payment', 'session:1');

        $dump = serialize($store);
        self::assertStringNotContainsString($nonce, $dump);
        self::assertStringNotContainsString('session:1', $dump);
    }

    public function testTheTtlMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new IntegrityNonces($this->cache, 0);
    }
}
