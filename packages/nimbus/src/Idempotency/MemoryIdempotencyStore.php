<?php

declare(strict_types=1);

namespace Nimbus\Idempotency;

/**
 * Bounded records and reservations for one worker: development and tests. Its
 * reservations stop concurrent repeats inside the worker (Fibers), not across
 * workers or servers; use a shared store such as Redis for those.
 */
final class MemoryIdempotencyStore implements IdempotencyStore, IdempotencyLock
{
    /** @var array<string, IdempotencyRecord> */
    private array $records = [];

    /** @var array<string, array{token: string, expiresAt: int}> */
    private array $leases = [];

    public function __construct(private readonly int $maximumRecords = 10_000)
    {
        if ($maximumRecords < 1) {
            throw new \InvalidArgumentException('Maximum idempotency records must be positive.');
        }
    }

    public function get(string $key, int $now): ?IdempotencyRecord
    {
        $record = $this->records[$key] ?? null;
        if ($record !== null && $record->expiresAt <= $now) {
            unset($this->records[$key]);
            return null;
        }
        return $record;
    }

    public function put(string $key, IdempotencyRecord $record): void
    {
        if (!isset($this->records[$key]) && count($this->records) >= $this->maximumRecords) {
            throw new \RuntimeException('The bounded idempotency store is full.');
        }
        $this->records[$key] = $record;
    }

    public function acquire(string $key, int $leaseSeconds): ?string
    {
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('Idempotency lease must be positive.');
        }
        $now = time();
        $lease = $this->leases[$key] ?? null;
        if ($lease !== null && $lease['expiresAt'] > $now) {
            return null;
        }
        if ($lease === null && count($this->leases) >= $this->maximumRecords) {
            $this->leases = array_filter($this->leases, static fn (array $held): bool => $held['expiresAt'] > $now);
            if (count($this->leases) >= $this->maximumRecords) {
                throw new \RuntimeException('The bounded idempotency store is full.');
            }
        }
        $token = bin2hex(random_bytes(16));
        $this->leases[$key] = ['token' => $token, 'expiresAt' => $now + $leaseSeconds];
        return $token;
    }

    public function release(string $key, string $token): void
    {
        if (isset($this->leases[$key]) && hash_equals($this->leases[$key]['token'], $token)) {
            unset($this->leases[$key]);
        }
    }
}

