<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

use AppAttest\Environment;

/** An attested App Attest key as an `AppAttestKeyStore` keeps it. */
final readonly class AppAttestKey
{
    /**
     * @param string $keyId The app's key ID: base64 of the 32-byte SHA-256 of the public key, as
     *        `DCAppAttestService.generateKey()` returns it.
     * @param string $publicKey The public key (PEM SubjectPublicKeyInfo).
     * @param int $counter The last accepted assertion counter (0 right after the attestation).
     */
    public function __construct(
        public string $keyId,
        public string $publicKey,
        public Environment $environment,
        public int $counter = 0,
    ) {
    }
}
