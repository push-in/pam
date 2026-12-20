<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

use AppAttest\Environment;
use Arcano\Database\DatabaseInterface;
use Arcano\Database\Exception\StatementException\ConstrainException;
use Nimbus\Database\ArcanoDatabaseProvider;

/**
 * Keeps App Attest keys in `app_attest_keys` (see `AppAttestKeysMigration`). The primary key on
 * `key_id` refuses a second attestation of a key, and the counter moves with a conditional
 * `UPDATE ... WHERE counter = :from`, so of two requests that replay one assertion only one wins.
 */
final readonly class DatabaseAppAttestKeyStore implements AppAttestKeyStore
{
    private const string TABLE = 'app_attest_keys';

    /** @var \Closure(): int */
    private \Closure $clock;

    /** @param (\Closure(): int)|null $clock Unix seconds; `time()` by default. */
    public function __construct(
        private ArcanoDatabaseProvider|DatabaseInterface $database,
        private ?string $connection = null,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    public function find(string $keyId): ?AppAttestKey
    {
        $row = $this->db()->select(['key_id', 'public_key', 'environment', 'counter'])->from(self::TABLE)
            ->where('key_id', $keyId)->limit(1)->fetchAll()[0] ?? null;
        if (!is_array($row) || !is_string($row['public_key'] ?? null) || !is_string($row['environment'] ?? null)) {
            return null;
        }
        $environment = Environment::tryFrom($row['environment']);
        $counter = $row['counter'] ?? null;
        if ($environment === null || !(is_int($counter) || (is_string($counter) && ctype_digit($counter)))) {
            return null;
        }
        return new AppAttestKey($keyId, $row['public_key'], $environment, (int) $counter);
    }

    public function add(AppAttestKey $key): bool
    {
        if ($this->find($key->keyId) !== null) {
            return false;
        }
        try {
            $this->db()->insert(self::TABLE)->values([
                'key_id' => $key->keyId,
                'public_key' => $key->publicKey,
                'environment' => $key->environment->value,
                'counter' => $key->counter,
                'created_at' => ($this->clock)(),
            ])->run();
        } catch (ConstrainException) {
            // Another request stored the same key between the find() and the insert.
            return false;
        }
        return true;
    }

    public function advanceCounter(string $keyId, int $from, int $to): bool
    {
        return $this->db()->update(self::TABLE, ['counter' => $to, 'last_used_at' => ($this->clock)()])
            ->where('key_id', $keyId)
            ->where('counter', $from)
            ->run() === 1;
    }

    private function db(): DatabaseInterface
    {
        return $this->database instanceof ArcanoDatabaseProvider
            ? $this->database->database($this->connection)
            : $this->database;
    }
}
