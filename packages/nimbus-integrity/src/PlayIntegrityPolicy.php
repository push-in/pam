<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

/**
 * What a decoded Play Integrity verdict must say to pass. The default accepts an app that Play
 * recognises (`PLAY_RECOGNIZED`) on a device that passes Play's device integrity check
 * (`MEETS_DEVICE_INTEGRITY`), with a token at most five minutes old, and does not look at the
 * licensing verdict. See https://developer.android.com/google/play/integrity/verdicts.
 */
final readonly class PlayIntegrityPolicy
{
    /**
     * @param list<string> $appRecognitionVerdicts Accepted `appIntegrity.appRecognitionVerdict`
     *        values. `UNRECOGNIZED_VERSION` (a build that Play does not know: sideloaded,
     *        re-signed or modified) and `UNEVALUATED` pass only when listed.
     * @param list<string> $deviceLabels Labels that `deviceIntegrity.deviceRecognitionVerdict`
     *        must all contain, for example `MEETS_STRONG_INTEGRITY`. Empty checks nothing.
     * @param list<string>|null $appLicensingVerdicts Accepted `accountDetails.appLicensingVerdict`
     *        values (`LICENSED`, `UNLICENSED`, `UNEVALUATED`), or null to accept any.
     * @param list<string> $certificateSha256Digests When not empty, one of
     *        `appIntegrity.certificateSha256Digest` (base64url SHA-256 of the signing certificate,
     *        as Play reports it) must be listed.
     * @param int $maxAgeSeconds How old `requestDetails.timestampMillis` may be. A token from more
     *        than a minute in the future is refused too (clock skew).
     */
    public function __construct(
        public array $appRecognitionVerdicts = ['PLAY_RECOGNIZED'],
        public array $deviceLabels = ['MEETS_DEVICE_INTEGRITY'],
        public ?array $appLicensingVerdicts = null,
        public array $certificateSha256Digests = [],
        public int $maxAgeSeconds = 300,
    ) {
        if ($appRecognitionVerdicts === []) {
            throw new \InvalidArgumentException('The policy must accept at least one app recognition verdict.');
        }
        if ($appLicensingVerdicts === []) {
            throw new \InvalidArgumentException('Pass null to accept any licensing verdict, not an empty list.');
        }
        if ($maxAgeSeconds < 1) {
            throw new \InvalidArgumentException('The maximum token age must be at least one second.');
        }
    }
}
