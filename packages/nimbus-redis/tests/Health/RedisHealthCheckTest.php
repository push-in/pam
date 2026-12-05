<?php

declare(strict_types=1);

namespace Nimbus\Tests\Health;

use Nimbus\Health\HealthState;
use Nimbus\Redis\Connection;
use Nimbus\Redis\RedisHealthCheck;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RedisHealthCheck::class)]
final class RedisHealthCheckTest extends TestCase
{
    public function testRedisCheckPings(): void
    {
        $up = new RedisHealthCheck(new ReplyingRedis('PONG'));
        $down = new RedisHealthCheck(new ReplyingRedis(new \RuntimeException('down')));

        self::assertSame(HealthState::Healthy, $up->check()->state);
        self::assertSame(HealthState::Unhealthy, $down->check()->state);
    }
}

final readonly class ReplyingRedis implements Connection
{
    public function __construct(private string|\Throwable $reply)
    {
    }

    public function command(array $arguments): mixed
    {
        if ($this->reply instanceof \Throwable) {
            throw $this->reply;
        }
        return $this->reply;
    }
}
