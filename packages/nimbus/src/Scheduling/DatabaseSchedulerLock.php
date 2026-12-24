<?php

declare(strict_types=1);

namespace Nimbus\Scheduling;

use Arcano\Database\DatabaseInterface;
use Arcano\Database\Exception\StatementException\ConstrainException;
use Nimbus\Database\ArcanoDatabaseProvider;

/**
 * A lock in the `scheduler_locks` table (see QueueTablesMigration): the primary
 * key lets exactly one insert win, and expired rows are cleared before trying.
 *
 * The Scheduler claims each minute of each task under its own key and never
 * releases it, so an expired row is rarely tried again: at most once a minute,
 * acquire() also clears the expired rows of every key, which keeps the table
 * at about an hour of claims per task. The owner tokens this instance keeps for
 * release() are cleared on the same schedule, once their lock has expired.
 */
final class DatabaseSchedulerLock implements SchedulerLock
{
    private const string TABLE = 'scheduler_locks';

    /** @var array<string, array{string, int}> Owner token of each key this instance holds, with its expiry. */
    private array $tokens = [];

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /** When this instance last cleared the expired rows of every key. */
    private ?int $prunedAt = null;

    /** @param (\Closure(): int)|null $clock Seconds since the epoch; defaults to time(). */
    public function __construct(
        private readonly ArcanoDatabaseProvider|DatabaseInterface $database,
        private readonly ?string $connection = null,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    public function acquire(string $key, int $seconds): bool
    {
        if (strlen($key) > 191) {
            throw new \InvalidArgumentException('Scheduler lock keys hold at most 191 bytes.');
        }
        $db = $this->db();
        $now = ($this->clock)();
        $expired = $db->delete(self::TABLE)->where('expires_at', '<=', $now);
        if ($this->prunedAt === null || $now - $this->prunedAt >= 60 || $now < $this->prunedAt) {
            $this->prunedAt = $now;
            foreach ($this->tokens as $heldKey => [, $expiresAt]) {
                if ($expiresAt <= $now) {
                    unset($this->tokens[$heldKey]);
                }
            }
        } else {
            $expired->where('name', $key);
        }
        $expired->run();
        $token = bin2hex(random_bytes(16));
        $expiresAt = $now + max(1, $seconds);
        try {
            $db->insert(self::TABLE)->values([
                'name' => $key,
                'owner' => $token,
                'expires_at' => $expiresAt,
            ])->run();
        } catch (ConstrainException) {
            return false;
        }
        $this->tokens[$key] = [$token, $expiresAt];
        return true;
    }

    public function release(string $key): void
    {
        $token = $this->tokens[$key][0] ?? null;
        if ($token === null) {
            return;
        }
        unset($this->tokens[$key]);
        $this->db()->delete(self::TABLE, ['name' => $key, 'owner' => $token])->run();
    }

    private function db(): DatabaseInterface
    {
        return $this->database instanceof ArcanoDatabaseProvider
            ? $this->database->database($this->connection)
            : $this->database;
    }
}
