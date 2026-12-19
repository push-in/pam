<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

use AppAttest\Exception\VerificationException;
use AppAttest\VerifiedAssertion;
use AppAttest\Verifier;

/**
 * App Attest on the server, over `jewei/app-attest-php` (which checks the certificate chain to
 * Apple's root, the nonce, the key ID, the App ID, the environment and the signatures): attest a
 * key once, store it, then check each assertion against it and move its counter.
 *
 * Arguments come as the app sends them: the key ID, the attestation and the assertion in base64,
 * as the `pam-native-integrity` plugin returns them. The challenge and the client data are what
 * the server rebuilt itself (its own nonce, the request body it received), never a value that the
 * request names as the one signed.
 */
final readonly class AppAttestVerifier
{
    /** @var \Closure(): \DateTimeImmutable */
    private \Closure $clock;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock The time of the certificate checks; now by default. */
    public function __construct(
        private Verifier $verifier,
        private AppAttestKeyStore $keys,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
    }

    /**
     * Verifies a key's attestation and stores the key.
     *
     * @param string $keyId The key ID from `generateKey()` (base64).
     * @param string $attestation The attestation object from `attestKey()` (base64).
     * @param string $challenge The one-time challenge the server gave the app, whose SHA-256 the
     *        app passed to `attestKey()` as `clientDataHash`.
     *
     * @throws IntegrityException
     */
    public function attest(string $keyId, string $attestation, #[\SensitiveParameter] string $challenge): AppAttestKey
    {
        $rawKeyId = self::decode($keyId, 32, 'key ID');
        try {
            $attested = $this->verifier->verifyAttestation(
                self::decode($attestation, Verifier::MAX_ATTESTATION_BYTES, 'attestation'),
                $rawKeyId,
                hash('sha256', $challenge, true),
                ($this->clock)(),
            );
        } catch (VerificationException $failure) {
            throw new IntegrityException($failure->failure->value, $failure->getMessage(), $failure);
        }
        $key = new AppAttestKey(base64_encode($attested->keyId), $attested->publicKey, $attested->environment);
        if (!$this->keys->add($key)) {
            throw new IntegrityException('key_already_attested', 'The key ID is already attested.');
        }
        return $key;
    }

    /**
     * Verifies an assertion of a stored key over `$clientData` and moves the key's counter to it.
     *
     * @param string $keyId The key ID (base64), as given to attest().
     * @param string $assertion The assertion from `generateAssertion()` (base64).
     * @param string $clientData The data whose SHA-256 the app signed, rebuilt by the server (for
     *        example the request body it received, with the server's nonce in it).
     *
     * @throws IntegrityException
     */
    public function assert(string $keyId, string $assertion, #[\SensitiveParameter] string $clientData): VerifiedAssertion
    {
        $key = $this->keys->find(base64_encode(self::decode($keyId, 32, 'key ID')));
        if ($key === null) {
            throw new IntegrityException('unknown_key', 'The key ID is not attested.');
        }
        try {
            $verified = $this->verifier->verifyAssertion(
                self::decode($assertion, Verifier::MAX_ASSERTION_BYTES, 'assertion'),
                $clientData,
                $key->publicKey,
                $key->counter,
                $key->environment,
            );
        } catch (VerificationException $failure) {
            throw new IntegrityException($failure->failure->value, $failure->getMessage(), $failure);
        }
        if (!$this->keys->advanceCounter($key->keyId, $key->counter, $verified->counter)) {
            // Another request moved the counter since find(): this assertion lost the race.
            throw new IntegrityException('counter_not_increased', 'The assertion counter was already used.');
        }
        return $verified;
    }

    /** Strict base64 (standard or URL alphabet) of 1 to `$maximum` bytes. */
    private static function decode(string $value, int $maximum, string $name): string
    {
        $bytes = strlen($value) <= intdiv($maximum + 2, 3) * 4 + 2
            ? base64_decode(strtr($value, '-_', '+/'), true)
            : false;
        if ($bytes === false || $bytes === '' || strlen($bytes) > $maximum) {
            throw new IntegrityException('malformed_input', sprintf('The %s is not base64 of 1 to %d bytes.', $name, $maximum));
        }
        return $bytes;
    }
}
