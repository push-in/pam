<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

/**
 * Where `AppAttestVerifier` keeps attested keys and their counters. The counter is the replay
 * guard, so `advanceCounter()` must be atomic: a compare-and-set that only one of two racing
 * requests wins. `DatabaseAppAttestKeyStore` is the implementation over the application's
 * database; implement this interface for another storage.
 */
interface AppAttestKeyStore
{
    public function find(string $keyId): ?AppAttestKey;

    /** Stores a newly attested key; false when the key ID is already stored. */
    public function add(AppAttestKey $key): bool;

    /** Moves the key's counter from `$from` to `$to`; false when it no longer is `$from`. */
    public function advanceCounter(string $keyId, int $from, int $to): bool;
}
