<?php

declare(strict_types=1);

namespace Nimbus\Cache;

use Nimbus\Runtime\SharedTables;
use Pam\Shared\Table;

/**
 * A cache store in a named PAM shared table (`Pam\Shared\Table`): every worker of one
 * `pam start` server reads and writes the same entries, so `remember()` computes a value
 * once, `forget()` in one worker is seen by the others, and `lock()` serializes workers.
 * The table lives in the server's memory: it is shared by the workers of one machine and is
 * empty again after the server stops. Use RedisCacheStore to share a cache across machines.
 *
 * Integers are kept as integers (so `increment()` is atomic); other values are PHP-serialized
 * into a fixed-size string column. A serialized value larger than `$valueBytes` is not stored
 * (the key is forgotten and a warning is logged), never truncated. Objects are restored only
 * for the classes in `$allowedClasses` (none by default), as in RedisCacheStore.
 *
 * The table has a fixed number of rows. Expired entries are skipped when read and dropped when
 * the table fills; when that frees less than 1/64 of the rows, the least recently written
 * entries are dropped too, so a new key is always stored.
 *
 * `add()` is atomic between workers without read-then-write: the shared table only offers an
 * atomic `incr()`, so the worker whose increment returns 1 wins. A missing key is claimed by
 * the increment that creates its row; an expired one by an increment of a claim row named
 * after the entry's generation (a random number written with every value), and the winner
 * checks that generation again before writing. `CacheLock` takes locks through it.
 */
final class SharedTableCacheStore implements Store, WindowCounter
{
    public const string DEFAULT_TABLE = 'nimbus_cache';

    private const int KEY_BYTES = 64;

    /** A row created by the claim of a missing key, before its value is written. */
    private const int EMPTY = 0;

    private const int INTEGER = 1;

    private const int SERIALIZED = 2;

    /** Seconds a claim row is kept (and a row in the middle of a claim is spared by sweeps). */
    private const float CLAIM_SECONDS = 10.0;

    private readonly Table $table;

    private readonly Table $claims;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    private int $writes = 0;

    private int $claimed = 0;

    private float $evictionWarnedAt = -INF;

    private float $sizeWarnedAt = -INF;

    /** @var array<string, float> Rows the last sweep of this worker found empty, with when they were first found. */
    private array $emptyAtLastSweep = [];

    /** @var array<string, float> Rows seen empty by this worker, with when they were first seen. */
    private array $emptySince = [];

    /**
     * @param bool|list<class-string> $allowedClasses Passed to unserialize().
     * @param ?\Closure(): float $clock Seconds since the epoch; microtime(true) by default.
     */
    public function __construct(
        ?Table $table = null,
        private readonly int $rows = 8_192,
        private readonly int $valueBytes = 8_192,
        private readonly bool|array $allowedClasses = false,
        string $name = self::DEFAULT_TABLE,
        ?Table $claims = null,
        ?\Closure $clock = null,
    ) {
        if ($rows < 1 || $valueBytes < 1 || $valueBytes > 16 * 1024 * 1024) {
            throw new \InvalidArgumentException('Shared cache store configuration is invalid.');
        }
        if ($table === null) {
            $table = new Table($rows, 0.2, $name, self::KEY_BYTES);
            $table->column('value', Table::TYPE_STRING, $valueBytes);
            $table->column('number', Table::TYPE_INT);
            $table->column('kind', Table::TYPE_INT);
            $table->column('generation', Table::TYPE_INT);
            $table->column('creating', Table::TYPE_INT);
            $table->column('expires_at', Table::TYPE_FLOAT);
            $table->column('written_at', Table::TYPE_FLOAT);
            $table->create();
        }
        if ($claims === null) {
            $claims = new Table($rows, 0.2, $name . '_claims', self::KEY_BYTES);
            $claims->column('claims', Table::TYPE_INT);
            $claims->column('claimed_at', Table::TYPE_FLOAT);
            $claims->create();
        }
        $this->table = $table;
        $this->claims = $claims;
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /** Whether the running PAM runtime offers named shared tables. */
    public static function available(): bool
    {
        return SharedTables::available();
    }

    /**
     * This store when the runtime offers shared tables; otherwise a MemoryStore of the worker,
     * with one warning in the log (the CLI, tests and PHP outside PAM have no shared tables).
     *
     * @param bool|list<class-string> $allowedClasses
     */
    public static function orMemoryStore(int $rows = 8_192, int $valueBytes = 8_192, bool|array $allowedClasses = false): Store
    {
        if (self::available()) {
            return new self(rows: $rows, valueBytes: $valueBytes, allowedClasses: $allowedClasses);
        }
        error_log('Nimbus SharedTableCacheStore: this runtime has no PAM shared tables (CLI, tests or PHP '
            . 'outside `pam start`), so the cache is a MemoryStore of each worker.');
        return new MemoryStore();
    }

    public function get(string $key): mixed
    {
        $row = $this->row(self::entryKey($key));
        if ($row === null || !$this->live($row)) {
            return null;
        }
        if ($row['kind'] === self::INTEGER) {
            return $row['number'];
        }
        $decoded = @unserialize($row['value'], ['allowed_classes' => $this->allowedClasses]);
        return $decoded === false && $row['value'] !== serialize(false) ? null : $decoded;
    }

    public function put(string $key, mixed $value, ?int $seconds = null): void
    {
        if ($seconds !== null && $seconds <= 0) {
            $this->forget($key);
            return;
        }
        $values = $this->encode($key, $value, $seconds);
        if ($values === null) {
            // Never leave the previous value behind a write that did not happen.
            $this->forget($key);
            return;
        }
        $this->write(self::entryKey($key), $values);
    }

    public function add(string $key, mixed $value, ?int $seconds = null): bool
    {
        if ($seconds !== null && $seconds <= 0) {
            return false;
        }
        $entryKey = self::entryKey($key);
        $row = $this->row($entryKey);
        if ($row !== null && $this->live($row)) {
            return false;
        }
        $values = $this->encode($key, $value, $seconds);
        if ($values === null || !$this->claim($entryKey, $row)) {
            return false;
        }
        return $this->write($entryKey, $values);
    }

    /**
     * Atomic between workers: every increment lands in the row's `number` column through the
     * table's `incr()`, and nothing overwrites a counter. A missing key starts from zero without
     * a ttl; so do an expired entry and a value that is not a counter (as in MemoryStore), which
     * one worker removes first, by winning the claim of the entry's generation, while the others
     * read the key again.
     */
    public function increment(string $key, int $by = 1): int
    {
        return $this->count($key, $by, 0.0);
    }

    public function incrementWindow(string $key, int $by, int $seconds): int
    {
        if ($seconds < 1) {
            throw new \InvalidArgumentException('A counter window must last at least one second.');
        }
        return $this->count($key, $by, $this->now() + $seconds);
    }

    private function count(string $key, int $by, float $expiresAt): int
    {
        $entryKey = self::entryKey($key);
        $deadline = null;
        for ($attempt = 0; ; ++$attempt) {
            $row = $this->row($entryKey);
            if ($row === null || $row['kind'] === self::EMPTY || ($row['kind'] === self::INTEGER && $this->live($row))) {
                $value = $this->addToCounter($entryKey, $row === null || $row['kind'] === self::EMPTY, $by, $expiresAt);
                if ($value !== null) {
                    return $value;
                }
            } elseif ($this->takeClaim(self::claimKey($entryKey, $row['generation']))) {
                // The entry may have been rewritten since it was read: only that entry goes.
                if (($this->row($entryKey)['generation'] ?? null) === $row['generation']) {
                    $this->table->del($entryKey);
                }
                continue;
            }
            // Another worker is restarting the counter, or the table had no room: read it again.
            if ($attempt >= 16) {
                $now = $this->now();
                $deadline ??= $now + 1.0;
                if ($now > $deadline) {
                    throw new \RuntimeException(sprintf('Nimbus SharedTableCacheStore: could not increment [%s].', $key));
                }
                usleep(50);
            }
        }
    }

    public function forget(string $key): void
    {
        $this->table->del(self::entryKey($key));
    }

    public function flush(): void
    {
        $keys = [];
        foreach ($this->table as $key => $row) {
            $keys[] = (string) $key;
        }
        foreach ($keys as $key) {
            $this->table->del($key);
        }
    }

    /**
     * Takes the right to write a key that holds no live value. `$row` is what this worker read:
     * null for a missing key, else an expired entry or a row another worker is claiming.
     *
     * @param ?array{value: string, number: int, kind: int, generation: int, creating: int, expires_at: float, written_at: float} $row
     */
    private function claim(string $entryKey, ?array $row): bool
    {
        if ($row === null || $row['kind'] === self::EMPTY) {
            // The increment that creates the row is the only one that returns 1.
            $claims = $this->table->incr($entryKey, 'creating');
            if ($claims === false) {
                $this->sweep(max(1, intdiv($this->rows, 64)));
                $claims = $this->table->incr($entryKey, 'creating');
            }
            if ($claims === 1) {
                // A put() may have created the row since it was read: then the key is not free.
                return ($this->row($entryKey)['kind'] ?? null) === self::EMPTY;
            }
            return $row !== null && $this->releaseAbandonedClaim($entryKey);
        }
        if (!$this->takeClaim(self::claimKey($entryKey, $row['generation']))) {
            return false;
        }
        // The entry may have been rewritten or removed since it was read.
        $current = $this->row($entryKey);
        return $current !== null && $current['generation'] === $row['generation'] && !$this->live($current);
    }

    /**
     * True for the one increment of the claim row that returns 1.
     *
     * @phpstan-impure
     */
    private function takeClaim(string $claimKey): bool
    {
        $claims = $this->claims->incr($claimKey, 'claims');
        if ($claims === false) {
            $this->sweepClaims(1.0);
            $claims = $this->claims->incr($claimKey, 'claims');
        }
        if ($claims !== 1) {
            return false;
        }
        $this->claims->set($claimKey, ['claimed_at' => $this->now()]);
        if ((++$this->claimed & 1023) === 0) {
            $this->sweepClaims(self::CLAIM_SECONDS);
        }
        return true;
    }

    /**
     * A row stays empty only while the worker that created it writes its value, a few
     * microseconds. One this worker sees empty for CLAIM_SECONDS belongs to a worker that died
     * in between: the workers that notice race for a claim row, and the winner replaces the
     * row with one it claims itself.
     */
    private function releaseAbandonedClaim(string $entryKey): bool
    {
        $now = $this->now();
        if (!isset($this->emptySince[$entryKey]) && count($this->emptySince) >= 1024) {
            $this->emptySince = [];
        }
        $since = $this->emptySince[$entryKey] ??= $now;
        if ($now - $since < self::CLAIM_SECONDS) {
            return false;
        }
        unset($this->emptySince[$entryKey]);
        $claimKey = self::claimKey($entryKey, 0);
        if (!$this->takeClaim($claimKey)) {
            $claimedAt = $this->claims->get($claimKey, 'claimed_at');
            if (!is_float($claimedAt) || $claimedAt > $now - self::CLAIM_SECONDS) {
                return false;
            }
            // The claim of an earlier release: it has done its job.
            $this->claims->del($claimKey);
            if (!$this->takeClaim($claimKey)) {
                return false;
            }
        }
        if (($this->row($entryKey)['kind'] ?? null) !== self::EMPTY) {
            return false;
        }
        $this->table->del($entryKey);
        return $this->table->incr($entryKey, 'creating') === 1;
    }

    /**
     * Adds to the counter in the row, or null when the table had no room. A new counter (a
     * missing row, or one in the middle of a claim) is marked as one before it counts: a partial
     * write keeps the `number` other workers may be adding to at the same moment, and an add()
     * that has not written yet then finds a live key.
     */
    private function addToCounter(string $entryKey, bool $new, int $by, float $expiresAt): ?int
    {
        if ($new && !$this->markCounter($entryKey, $expiresAt)) {
            return null;
        }
        $value = $this->table->incr($entryKey, 'number', $by);
        if (!is_int($value)) {
            return null;
        }
        // A forget() between the mark and the increment lets the increment create the row anew.
        if ($value === $by && ($this->row($entryKey)['kind'] ?? null) === self::EMPTY) {
            $this->markCounter($entryKey, $expiresAt);
        }
        return $value;
    }

    private function markCounter(string $entryKey, float $expiresAt): bool
    {
        return $this->write($entryKey, [
            'kind' => self::INTEGER,
            'generation' => random_int(1, PHP_INT_MAX),
            'expires_at' => $expiresAt,
            'written_at' => $this->now(),
        ]);
    }

    /**
     * Serialized or integer columns for the value, or null (and a warning) when it does not fit.
     *
     * @return ?array<string, int|float|string>
     */
    private function encode(string $key, mixed $value, ?int $seconds): ?array
    {
        $expiresAt = $seconds === null ? 0.0 : $this->now() + $seconds;
        if (is_int($value)) {
            return $this->integer($value, $expiresAt);
        }
        $serialized = serialize($value);
        if (strlen($serialized) > $this->valueBytes) {
            $now = $this->now();
            if ($now - $this->sizeWarnedAt >= 60.0) {
                $this->sizeWarnedAt = $now;
                error_log(sprintf(
                    'Nimbus SharedTableCacheStore: a value of %d bytes for [%s] does not fit the %d-byte column, '
                        . 'so it was not cached. Raise valueBytes or cache a smaller value.',
                    strlen($serialized),
                    strlen($key) > 80 ? substr($key, 0, 80) . '...' : $key,
                    $this->valueBytes,
                ));
            }
            return null;
        }
        return [
            'value' => $serialized,
            'number' => 0,
            'kind' => self::SERIALIZED,
            'generation' => random_int(1, PHP_INT_MAX),
            'expires_at' => $expiresAt,
            'written_at' => $this->now(),
        ];
    }

    /** @return array<string, int|float|string> */
    private function integer(int $value, float $expiresAt): array
    {
        return [
            'value' => '',
            'number' => $value,
            'kind' => self::INTEGER,
            'generation' => random_int(1, PHP_INT_MAX),
            'expires_at' => $expiresAt,
            'written_at' => $this->now(),
        ];
    }

    /** @param array<string, int|float|string> $values */
    private function write(string $entryKey, array $values): bool
    {
        if ($this->table->set($entryKey, $values)) {
            if ((++$this->writes & 4095) === 0 && $this->table->count() > intdiv($this->rows * 3, 4)) {
                $this->sweep();
            }
            return true;
        }
        // Full table: make room for a batch of new keys and try once more.
        $this->sweep(max(1, intdiv($this->rows, 64)));
        return $this->table->set($entryKey, $values);
    }

    /**
     * Drops the expired entries and, when they are fewer than `$atLeast`, the least recently
     * written live ones up to that number. Rows in the middle of a claim are kept.
     */
    private function sweep(int $atLeast = 0): void
    {
        $now = $this->now();
        $expired = [];
        $live = [];
        $empty = [];
        foreach ($this->table as $key => $row) {
            $expiresAt = (float) ($row['expires_at'] ?? 0.0);
            $writtenAt = (float) ($row['written_at'] ?? 0.0);
            if ((int) ($row['kind'] ?? self::EMPTY) === self::EMPTY) {
                // Empty for CLAIM_SECONDS: the worker that claimed it died before writing the value.
                $seenAt = $this->emptyAtLastSweep[(string) $key] ?? $now;
                if ($seenAt <= $now - self::CLAIM_SECONDS) {
                    $expired[] = (string) $key;
                } else {
                    $empty[(string) $key] = $seenAt;
                }
                continue;
            }
            if ($expiresAt > 0.0 && $expiresAt <= $now) {
                // A row that expired a moment ago may be the subject of a claim; spare it for now.
                if ($expiresAt <= $now - self::CLAIM_SECONDS || $atLeast > 0) {
                    $expired[] = (string) $key;
                }
            } elseif ($atLeast > 0) {
                $live[(string) $key] = $writtenAt;
            }
        }
        $this->emptyAtLastSweep = $empty;
        foreach ($expired as $key) {
            $this->table->del($key);
        }
        $missing = $atLeast - count($expired);
        if ($missing <= 0) {
            return;
        }
        asort($live);
        $dropped = 0;
        foreach (array_keys(array_slice($live, 0, $missing, true)) as $key) {
            $dropped += $this->table->del((string) $key) ? 1 : 0;
        }
        if ($dropped > 0 && $now - $this->evictionWarnedAt >= 60.0) {
            $this->evictionWarnedAt = $now;
            error_log(sprintf(
                'Nimbus SharedTableCacheStore: the shared table is full (%d rows), so %d live entries were '
                    . 'dropped to store new keys. Give the store more rows if this is regular traffic.',
                $this->rows,
                $dropped,
            ));
        }
    }

    /** Drops the claims taken more than `$seconds` ago: each one decided a race long over. */
    private function sweepClaims(float $seconds): void
    {
        $threshold = $this->now() - $seconds;
        $old = [];
        foreach ($this->claims as $key => $row) {
            if ((float) ($row['claimed_at'] ?? 0.0) < $threshold) {
                $old[] = (string) $key;
            }
        }
        foreach ($old as $key) {
            $this->claims->del($key);
        }
    }

    /** @return ?array{value: string, number: int, kind: int, generation: int, creating: int, expires_at: float, written_at: float} */
    private function row(string $entryKey): ?array
    {
        $row = $this->table->get($entryKey);
        if (!is_array($row)) {
            return null;
        }
        $kind = (int) ($row['kind'] ?? self::EMPTY);
        if ($kind !== self::EMPTY) {
            unset($this->emptySince[$entryKey]);
        }
        return [
            'value' => (string) ($row['value'] ?? ''),
            'number' => (int) ($row['number'] ?? 0),
            'kind' => $kind,
            'generation' => (int) ($row['generation'] ?? 0),
            'creating' => (int) ($row['creating'] ?? 0),
            'expires_at' => (float) ($row['expires_at'] ?? 0.0),
            'written_at' => (float) ($row['written_at'] ?? 0.0),
        ];
    }

    /** @param array{kind: int, expires_at: float} $row */
    private function live(array $row): bool
    {
        return $row['kind'] !== self::EMPTY && ($row['expires_at'] <= 0.0 || $row['expires_at'] > $this->now());
    }

    private function now(): float
    {
        return ($this->clock)();
    }

    /** Keys of any length fit the table's fixed key size. */
    private static function entryKey(string $key): string
    {
        return strlen($key) <= 48 && !str_starts_with($key, '#') ? $key : '#' . substr(hash('sha256', $key), 0, 40);
    }

    private static function claimKey(string $entryKey, int $generation): string
    {
        return substr(hash('sha256', $entryKey . "\0" . $generation), 0, 48);
    }
}
