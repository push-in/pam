<?php

declare(strict_types=1);

namespace Nimbus\Tests\Redis;

use Nimbus\Redis\Connection;
use Nimbus\Redis\RedisOAuthStateStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RedisOAuthStateStore::class)]
final class RedisOAuthStateStoreTest extends TestCase
{
    public function testStatesAreReadOnce(): void
    {
        $redis = new GetDelRedis();
        $states = new RedisOAuthStateStore($redis, 'nimbus-test:oauth:');
        $states->put('state-1', ['provider' => 'github', 'verifier' => 'v'], time() + 60);

        self::assertSame(['provider' => 'github', 'verifier' => 'v'], $states->pull('state-1', time()));
        self::assertNull($states->pull('state-1', time()));
        self::assertNull($states->pull('state-2', time()));
    }

    public function testExpiredStatesAreRefused(): void
    {
        $states = new RedisOAuthStateStore(new GetDelRedis());
        $states->put('state-1', ['provider' => 'github'], time() + 60);

        self::assertNull($states->pull('state-1', time() + 120));
    }
}

/** SET ... EXAT and GETDEL, the two commands of the OAuth state store. */
final class GetDelRedis implements Connection
{
    /** @var array<string, string> */
    private array $values = [];

    public function command(array $arguments): mixed
    {
        $key = (string) $arguments[1];
        if ($arguments[0] === 'SET') {
            $this->values[$key] = (string) $arguments[2];
            return 'OK';
        }
        $value = $this->values[$key] ?? null;
        unset($this->values[$key]);
        return $value;
    }
}
