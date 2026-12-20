<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

/** A Play Integrity verdict that passed the policy, from `PlayIntegrityVerifier::verify()`. */
final readonly class PlayIntegrityVerdict
{
    /**
     * @param list<string> $deviceRecognitionVerdict
     * @param array<string, mixed> $payload The whole decoded `tokenPayloadExternal`, for the
     *        fields the policy does not read (`environmentDetails`, `recentDeviceActivity`...).
     */
    public function __construct(
        public string $appRecognitionVerdict,
        public array $deviceRecognitionVerdict,
        public ?string $appLicensingVerdict,
        public ?string $versionCode,
        public int $timestampMillis,
        public array $payload,
    ) {
    }
}
