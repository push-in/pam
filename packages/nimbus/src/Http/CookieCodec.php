<?php

declare(strict_types=1);

namespace Nimbus\Http;

use Nimbus\Security\Crypt;
use Nimbus\Security\DecryptException;

/**
 * Encrypts (`Crypt`) or signs (HMAC-SHA256) cookie values. The cookie name is bound into
 * each value, so a value cannot be moved from one cookie to another.
 *
 * An encrypted value starts with an HMAC of the cookie name under a key derived from the
 * application key, so a value the application encrypts for its own use (an id in a URL,
 * say) can never pass for a cookie, even when its owner chose the bytes. `fromEnvironment()`
 * also encrypts cookies with their own derived keys, apart from the application's `Crypt`.
 */
final readonly class CookieCodec
{
    private string $signingKey;

    /** @var non-empty-list<string> the current name-binding key first, then those of previous keys */
    private array $bindingKeys;

    /**
     * @param list<string> $previousKeys raw APP_PREVIOUS_KEYS, so cookies written before a key
     *                                   rotation still unbind (pass the same keys to the Crypt)
     */
    public function __construct(
        private Crypt $crypt,
        #[\SensitiveParameter] string $key,
        #[\SensitiveParameter] array $previousKeys = [],
    ) {
        foreach ([$key, ...$previousKeys] as $candidate) {
            if (strlen($candidate) < 32) {
                throw new \InvalidArgumentException('The cookie signing key must have at least 32 bytes.');
            }
        }
        $this->signingKey = hash_hmac('sha256', 'nimbus-cookie-signature', $key, true);
        $this->bindingKeys = array_map(
            static fn (string $candidate): string => hash_hmac('sha256', 'nimbus.cookie-name.v1', $candidate, true),
            [$key, ...$previousKeys],
        );
    }

    /**
     * Uses APP_KEY (`base64:...`); encrypted cookies of APP_PREVIOUS_KEYS still decrypt. Cookies
     * are encrypted with keys derived from those (`nimbus.cookie-encryption.v1`), never with the
     * keys the application's own `Crypt` uses.
     */
    public static function fromEnvironment(): self
    {
        $key = Crypt::keyFromEnvironment();
        $previousKeys = Crypt::previousKeysFromEnvironment();
        return new self(
            new Crypt(self::encryptionKey($key), array_map(self::encryptionKey(...), $previousKeys)),
            $key,
            $previousKeys,
        );
    }

    /** The cookie encryption key derived from an application key. */
    private static function encryptionKey(#[\SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', 'nimbus.cookie-encryption.v1', $key, true);
    }

    public function encrypt(string $name, string $value): string
    {
        return $this->crypt->encrypt($this->namePrefix($name, $this->bindingKeys[0]) . $value);
    }

    /** The plaintext, or null when the value was not encrypted for this cookie with this key. */
    public function decrypt(string $name, string $payload): ?string
    {
        try {
            $plaintext = $this->crypt->decrypt($payload);
        } catch (DecryptException) {
            return null;
        }
        foreach ($this->bindingKeys as $bindingKey) {
            $prefix = $this->namePrefix($name, $bindingKey);
            if (strlen($plaintext) >= strlen($prefix) && hash_equals($prefix, substr($plaintext, 0, strlen($prefix)))) {
                return substr($plaintext, strlen($prefix));
            }
        }
        return null;
    }

    /** `value.signature`: readable by the client, but tamper-evident. */
    public function sign(string $name, string $value): string
    {
        return $value . '.' . $this->signature($name, $value);
    }

    /** The value, or null when the signature does not match. */
    public function verify(string $name, string $payload): ?string
    {
        $separator = strrpos($payload, '.');
        if ($separator === false) {
            return null;
        }
        $value = substr($payload, 0, $separator);
        return hash_equals($this->signature($name, $value), substr($payload, $separator + 1)) ? $value : null;
    }

    private function signature(string $name, string $value): string
    {
        // Already keyed: the HMAC covers the name, so signed cookies keep their format.
        return rtrim(strtr(base64_encode(hash_hmac('sha256', hash('sha256', $name, true) . $value, $this->signingKey, true)), '+/', '-_'), '=');
    }

    private function namePrefix(string $name, string $bindingKey): string
    {
        return hash_hmac('sha256', $name, $bindingKey, true);
    }
}
