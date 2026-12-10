<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor;

use Arcano\Database\DatabaseInterface;
use Arcano\Database\Injection\Expression;
use Nimbus\Database\ArcanoDatabaseProvider;

/**
 * Database access, clock and the pending challenges shared by `TwoFactor`, `Passkeys` and
 * `TwoFactorLogin`. A challenge token is 256 random bits shown once; only its SHA-256 is
 * stored, so a database read does not reveal usable tokens.
 */
final readonly class TwoFactorStore
{
    /** @var \Closure(): int */
    private \Closure $clock;

    /** @param (\Closure(): int)|null $clock */
    public function __construct(
        private ArcanoDatabaseProvider|DatabaseInterface $database,
        private ?string $connection = null,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    public function db(): DatabaseInterface
    {
        return $this->database instanceof ArcanoDatabaseProvider
            ? $this->database->database($this->connection)
            : $this->database;
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    /**
     * Stores a challenge and returns its token.
     *
     * @param array<string, mixed> $payload
     */
    public function createChallenge(string $purpose, string $subject, array $payload, int $ttlSeconds): string
    {
        $token = bin2hex(random_bytes(32));
        $now = $this->now();
        $this->db()->insert('two_factor_challenges')->values([
            'id' => hash('sha256', $token),
            'purpose' => $purpose,
            'subject' => $subject,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'attempts' => 0,
            'expires_at' => $now + $ttlSeconds,
            'created_at' => $now,
        ])->run();
        return $token;
    }

    /**
     * The live challenge of the token and purpose: its id, subject, payload and failed attempts.
     *
     * @return array{id: string, subject: string, payload: array<string, mixed>, attempts: int}|null
     */
    public function challenge(string $purpose, #[\SensitiveParameter] string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            return null;
        }
        $id = hash('sha256', $token);
        $row = $this->db()->select(['id', 'subject', 'payload', 'attempts', 'expires_at'])->from('two_factor_challenges')
            ->where('id', $id)->where('purpose', $purpose)->limit(1)->fetchAll()[0] ?? null;
        if (!is_array($row) || self::int($row['expires_at'] ?? null) < $this->now()) {
            return null;
        }
        $payload = is_string($row['payload'] ?? null) ? json_decode($row['payload'], true, 32) : null;
        $keyed = [];
        foreach (is_array($payload) ? $payload : [] as $key => $value) {
            $keyed[(string) $key] = $value;
        }
        return [
            'id' => $id,
            'subject' => self::string($row['subject'] ?? null),
            'payload' => $keyed,
            'attempts' => self::int($row['attempts'] ?? null),
        ];
    }

    /**
     * Counts an attempt on a live challenge before its code is checked. The conditional update
     * only succeeds while fewer than `$maximum` attempts were made, so concurrent requests cannot
     * check more codes than that; returns false (and deletes the challenge) once none is left.
     */
    public function reserveChallengeAttempt(string $id, int $maximum): bool
    {
        $reserved = $this->db()->update('two_factor_challenges', ['attempts' => new Expression('attempts + 1')])
            ->where('id', $id)
            ->where('attempts', '<', $maximum)
            ->where('expires_at', '>=', $this->now())
            ->run() === 1;
        if (!$reserved) {
            $this->deleteChallenge($id);
        }
        return $reserved;
    }

    /** After a wrong code: deletes the challenge once `$maximum` attempts were made; true while it is still usable. */
    public function challengeHasAttemptsLeft(string $id, int $maximum): bool
    {
        $this->db()->delete('two_factor_challenges')->where('id', $id)->where('attempts', '>=', $maximum)->run();
        return $this->db()->select(['id'])->from('two_factor_challenges')->where('id', $id)->limit(1)->fetchAll() !== [];
    }

    /**
     * Counts a failed attempt; returns false (and deletes the challenge) once `$maximum` is reached.
     *
     * @deprecated Counts from the `$attempts` read before the code was checked, so concurrent requests
     *             can check more codes than `$maximum`; use reserveChallengeAttempt() before checking a
     *             code and challengeHasAttemptsLeft() after a wrong one.
     */
    public function failChallenge(string $id, int $attempts, int $maximum): bool
    {
        if ($attempts + 1 >= $maximum) {
            $this->deleteChallenge($id);
            return false;
        }
        $this->db()->update('two_factor_challenges', ['attempts' => $attempts + 1], ['id' => $id])->run();
        return true;
    }

    /** Deletes the challenge; true only for the caller that deleted it (single use under concurrency). */
    public function deleteChallenge(string $id): bool
    {
        return $this->db()->delete('two_factor_challenges', ['id' => $id])->run() === 1;
    }

    /** Deletes the expired challenges and returns how many. */
    /**
     * Deletes the subject's WebAuthn credentials (`webauthn_credentials`) of one kind
     * (`Passkeys::KIND_PASSKEY`, `Passkeys::KIND_RESTORE`), or of every kind when null, and
     * returns how many.
     */
    public function deleteWebauthnCredentials(string $subject, ?string $kind = null): int
    {
        if ($subject === '') {
            return 0;
        }
        $where = $kind === null ? ['subject' => $subject] : ['subject' => $subject, 'kind' => $kind];
        return $this->db()->delete('webauthn_credentials', $where)->run();
    }

    public function pruneChallenges(): int
    {
        return $this->db()->delete('two_factor_challenges')->where('expires_at', '<', $this->now())->run();
    }

    public static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    public static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    public static function assertSubject(string $subject): void
    {
        if ($subject === '' || strlen($subject) > 191) {
            throw new \InvalidArgumentException('A subject has 1 to 191 characters.');
        }
    }
}
