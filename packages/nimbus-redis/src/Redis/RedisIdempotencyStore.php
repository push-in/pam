<?php

declare(strict_types=1);

namespace Nimbus\Redis;

use Nimbus\Idempotency\IdempotencyLock;
use Nimbus\Idempotency\IdempotencyRecord;
use Nimbus\Idempotency\IdempotencyStore;

/**
 * Records and key reservations shared by every worker and server. A reservation is a
 * `RedisLock` (`SET NX EX`, released by its owner through a compare-and-delete), so a
 * worker that dies mid-request frees the key when the lease ends.
 */
final readonly class RedisIdempotencyStore implements IdempotencyStore, IdempotencyLock
{
    public function __construct(
        private Connection $redis,
        private string $prefix = 'nimbus:idempotency:',
    ) {
    }

    public function get(string $key, int $now): ?IdempotencyRecord
    {
        $decoded = SnapshotCodec::decode($this->redis->command(['GET', $this->prefix . $key]));
        if ($decoded === null) {
            return null;
        }
        [$snapshot, $data] = $decoded;
        $expiresAt = $data['expiresAt'] ?? null;
        $fingerprint = $data['fingerprint'] ?? null;
        if (!is_int($expiresAt) || !is_string($fingerprint) || $expiresAt <= $now) {
            return null;
        }
        return new IdempotencyRecord($fingerprint, $snapshot, $expiresAt);
    }

    public function acquire(string $key, int $leaseSeconds): ?string
    {
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('Idempotency lease must be positive.');
        }
        $token = bin2hex(random_bytes(16));
        return $this->lock($key, $leaseSeconds, $token)->acquire() ? $token : null;
    }

    public function release(string $key, string $token): void
    {
        $this->lock($key, 0, $token)->release();
    }

    public function put(string $key, IdempotencyRecord $record): void
    {
        $this->redis->command([
            'SET',
            $this->prefix . $key,
            SnapshotCodec::encode($record->response, ['fingerprint' => $record->fingerprint, 'expiresAt' => $record->expiresAt]),
            'EXAT',
            $record->expiresAt,
        ]);
    }

    private function lock(string $key, int $seconds, string $token): RedisLock
    {
        return new RedisLock($this->redis, $key, $seconds, $token, $this->prefix . 'lock:');
    }
}
