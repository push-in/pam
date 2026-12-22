<?php

declare(strict_types=1);

namespace Nimbus\Maintenance;

/**
 * What `bin/nimbus down` wrote: the answer to send and who still gets through.
 * Only the SHA-256 of the bypass secret is kept, never the secret itself.
 */
final readonly class MaintenanceState
{
    /** @param list<string> $allow Extra paths served during maintenance; a trailing `*` matches a prefix. */
    public function __construct(
        public int $since,
        public int $status = 503,
        public ?int $retryAfter = null,
        public array $allow = [],
        public ?string $message = null,
        public ?string $secretHash = null,
    ) {
        if ($status < 400 || $status > 599) {
            throw new \InvalidArgumentException('The maintenance status must be between 400 and 599.');
        }
        if ($retryAfter !== null && ($retryAfter < 1 || $retryAfter > 604_800)) {
            throw new \InvalidArgumentException('Retry-After must be between 1 second and 7 days.');
        }
        if (count($allow) > 64) {
            throw new \InvalidArgumentException('At most 64 paths may be allowed during maintenance.');
        }
        foreach ($allow as $path) {
            if (strlen($path) > 255 || preg_match('#^/[^\s]*$#D', $path) !== 1) {
                throw new \InvalidArgumentException('Allowed paths must start with "/" and contain no spaces.');
            }
        }
        if ($message !== null && ($message === '' || strlen($message) > 255 || preg_match('/[\r\n]/', $message) === 1)) {
            throw new \InvalidArgumentException('The maintenance message must be a single line of at most 255 bytes.');
        }
        if ($secretHash !== null && preg_match('/^[0-9a-f]{64}$/D', $secretHash) !== 1) {
            throw new \InvalidArgumentException('The secret hash must be a SHA-256 hex digest.');
        }
    }

    public static function hashSecret(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** Whether `$path` is one of the extra paths of this state. */
    public function allows(string $path): bool
    {
        return self::matches($path, $this->allow);
    }

    public function acceptsSecret(string $secret): bool
    {
        return $this->secretHash !== null && $secret !== '' && hash_equals($this->secretHash, self::hashSecret($secret));
    }

    /** The bypass cookie value: its expiry and an HMAC keyed by the secret hash. */
    public function bypassCookie(int $expiresAt): string
    {
        return $expiresAt . '.' . hash_hmac('sha256', (string) $expiresAt, $this->secretHash ?? '');
    }

    public function acceptsCookie(string $value, int $now): bool
    {
        if ($this->secretHash === null || preg_match('/^(\d{1,12})\.[0-9a-f]{64}$/D', $value, $parts) !== 1) {
            return false;
        }
        $expiresAt = (int) $parts[1];
        return $expiresAt > $now && hash_equals($this->bypassCookie($expiresAt), $value);
    }

    /**
     * Exact patterns ignore a trailing slash on either side, as the router does
     * (`/health/` is the `/health` route).
     *
     * @param list<string> $patterns
     * @internal
     */
    public static function matches(string $path, array $patterns): bool
    {
        $trimmed = self::trimSlash($path);
        foreach ($patterns as $pattern) {
            if (str_ends_with($pattern, '*')
                ? str_starts_with($path, substr($pattern, 0, -1))
                : self::trimSlash($pattern) === $trimmed
            ) {
                return true;
            }
        }
        return false;
    }

    private static function trimSlash(string $path): string
    {
        return rtrim($path, '/') ?: '/';
    }

    /** @return array{since: int, status: int, retry: int|null, allow: list<string>, message: string|null, secret: string|null} */
    public function toArray(): array
    {
        return [
            'since' => $this->since,
            'status' => $this->status,
            'retry' => $this->retryAfter,
            'allow' => $this->allow,
            'message' => $this->message,
            'secret' => $this->secretHash,
        ];
    }

    /** Reads `toArray()` back; anything unreadable falls back to a plain 503 without bypass. */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data)) {
            return new self(0);
        }
        $allow = is_array($data['allow'] ?? null) ? array_values(array_filter($data['allow'], is_string(...))) : [];
        try {
            return new self(
                is_int($data['since'] ?? null) ? $data['since'] : 0,
                is_int($data['status'] ?? null) ? $data['status'] : 503,
                is_int($data['retry'] ?? null) ? $data['retry'] : null,
                $allow,
                is_string($data['message'] ?? null) ? $data['message'] : null,
                is_string($data['secret'] ?? null) ? $data['secret'] : null,
            );
        } catch (\InvalidArgumentException) {
            return new self(0);
        }
    }
}
