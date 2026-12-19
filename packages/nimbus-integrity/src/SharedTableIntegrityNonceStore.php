<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

use Pam\Shared\Table;

/**
 * Nonces in a named PAM shared table (`Pam\Shared\Table`), so a nonce issued by one worker of
 * `pam start` can be spent on any other, without Redis. The rows live in the server's shared
 * memory: they survive worker recycling and are gone when the server stops. Several servers
 * need `CacheIntegrityNonceStore` over a shared cache instead.
 *
 * A nonce is spent by deleting its row, which the runtime does under the row's lock: of two
 * workers that race with the same nonce, only one deletes it. The table has a fixed number of
 * rows (memory is only committed as rows are written). Expired rows are dropped when the table
 * passes three quarters of its size and when it is full; a table full of live nonces refuses new
 * ones (`put()` returns false) rather than dropping a nonce that a client is about to spend.
 */
final class SharedTableIntegrityNonceStore implements IntegrityNonceStore
{
    public const string DEFAULT_TABLE = 'nimbus_integrity_nonces';

    private const int HASH_LENGTH = 64;

    private readonly Table $table;

    private int $written = 0;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param Table|null $table An open table with the columns of this store; by default the
     *                          named table `$name`, which every worker opens with the same size.
     * @param (\Closure(): int)|null $clock Unix seconds; `time()` by default.
     */
    public function __construct(
        ?Table $table = null,
        private readonly int $rows = 65_536,
        string $name = self::DEFAULT_TABLE,
        ?\Closure $clock = null,
    ) {
        if ($rows < 1) {
            throw new \InvalidArgumentException('The nonce table needs at least one row.');
        }
        if ($table === null) {
            $table = new Table($rows, 0.2, $name, self::HASH_LENGTH);
            $table->column('purpose', Table::TYPE_STRING, self::HASH_LENGTH);
            $table->column('binding', Table::TYPE_STRING, self::HASH_LENGTH);
            $table->column('expires', Table::TYPE_INT);
            $table->create();
        }
        $this->table = $table;
        $this->clock = $clock ?? time(...);
    }

    /** Whether the running PAM runtime offers named shared tables. */
    public static function available(): bool
    {
        return class_exists(Table::class) && Table::available();
    }

    public function put(string $key, string $purpose, ?string $binding, int $expiresAt, int $ttlSeconds): bool
    {
        unset($ttlSeconds);
        $row = ['purpose' => $purpose, 'binding' => $binding ?? '', 'expires' => $expiresAt];
        if ($this->insert($key, $row)) {
            return true;
        }
        // A full table gets one more try once its expired rows are gone.
        return $this->dropExpired() > 0 && $this->insert($key, $row);
    }

    public function find(string $key): ?array
    {
        $row = $this->table->get($key);
        if (!is_array($row) || !is_string($row['purpose'] ?? null) || !is_int($row['expires'] ?? null)) {
            return null;
        }
        $binding = $row['binding'] ?? '';
        return [
            'purpose' => $row['purpose'],
            'binding' => is_string($binding) && $binding !== '' ? $binding : null,
            'expires' => $row['expires'],
        ];
    }

    public function spend(string $key, int $ttlSeconds): bool
    {
        unset($ttlSeconds);
        return $this->table->del($key);
    }

    /**
     * Writes the row; true when the table had room for it.
     *
     * @param array{purpose: string, binding: string, expires: int} $row
     * @phpstan-impure
     */
    private function insert(string $key, array $row): bool
    {
        if (!$this->table->set($key, $row)) {
            return false;
        }
        if ((++$this->written & 1023) === 0 && $this->table->count() > intdiv($this->rows * 3, 4)) {
            $this->dropExpired();
        }
        return true;
    }

    /** Deletes the rows past their expiry; the number deleted. */
    private function dropExpired(): int
    {
        $now = ($this->clock)();
        $expired = [];
        foreach ($this->table as $key => $row) {
            if ((int) ($row['expires'] ?? 0) <= $now) {
                $expired[] = (string) $key;
            }
        }
        $dropped = 0;
        foreach ($expired as $key) {
            $dropped += $this->table->del($key) ? 1 : 0;
        }
        return $dropped;
    }
}
