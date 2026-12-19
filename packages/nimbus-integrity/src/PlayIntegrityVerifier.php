<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

use Nimbus\Http\Client\ConnectionException;
use Nimbus\Http\Client\Factory;

/**
 * Verifies Play Integrity tokens on the server: Google's `decodeIntegrityToken` decrypts and
 * checks the token's signature, then this class checks that it was made for this app and this
 * request, recently, and that the verdicts pass the policy. Every failure throws: a token is
 * only good when every check passed, and an unreachable Google refuses too (fails closed).
 *
 * See https://developer.android.com/google/play/integrity/standard#decrypt-and-verify.
 */
final readonly class PlayIntegrityVerifier
{
    public const string ENDPOINT = 'https://playintegrity.googleapis.com/v1/';

    /** Tokens are a few kilobytes; a larger value is not one and is not sent to Google. */
    private const int MAX_TOKEN_BYTES = 16384;

    /** @var \Closure(): int */
    private \Closure $clock;

    /** @param (\Closure(): int)|null $clock Unix seconds; `time()` by default. */
    public function __construct(
        private string $packageName,
        private GoogleAccessTokens $tokens,
        private Factory $http,
        private PlayIntegrityPolicy $policy = new PlayIntegrityPolicy(),
        ?\Closure $clock = null,
    ) {
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+$/D', $packageName) !== 1) {
            throw new \InvalidArgumentException('The package name must be an Android application ID, such as com.example.app.');
        }
        $this->clock = $clock ?? time(...);
    }

    /**
     * Decodes and checks a token.
     *
     * @param string $expectedRequestHash What the app passed as `requestHash` (standard request)
     *        or `nonce` (classic request), computed again on the server from the request it
     *        received, for example `base64_encode(hash('sha256', $body, true))`. Never a value
     *        taken from the request as it is.
     *
     * @throws IntegrityException
     */
    public function verify(#[\SensitiveParameter] string $token, string $expectedRequestHash): PlayIntegrityVerdict
    {
        if ($token === '' || strlen($token) > self::MAX_TOKEN_BYTES || preg_match('/^[A-Za-z0-9._=-]+$/D', $token) !== 1) {
            throw new IntegrityException('malformed_token', 'The integrity token is empty, too long or not a JWE.');
        }
        if ($expectedRequestHash === '') {
            throw new \InvalidArgumentException('The expected request hash must not be empty.');
        }
        $payload = $this->decode($token);

        $request = self::map($payload, 'requestDetails');
        if (($request['requestPackageName'] ?? null) !== $this->packageName) {
            throw new IntegrityException('package_mismatch', 'The token was requested by another package.');
        }
        $bound = $request['requestHash'] ?? $request['nonce'] ?? null;
        if (!is_string($bound) || !hash_equals($expectedRequestHash, $bound)) {
            throw new IntegrityException('request_hash_mismatch', 'The token was made for another request.');
        }
        $timestamp = $request['timestampMillis'] ?? null;
        $timestamp = is_string($timestamp) && ctype_digit($timestamp) ? (int) $timestamp : (is_int($timestamp) ? $timestamp : null);
        $now = ($this->clock)() * 1000;
        if ($timestamp === null || $timestamp < $now - $this->policy->maxAgeSeconds * 1000 || $timestamp > $now + 60_000) {
            throw new IntegrityException('stale_token', 'The token is too old, or from the future.');
        }

        $app = self::map($payload, 'appIntegrity');
        $appVerdict = $app['appRecognitionVerdict'] ?? null;
        if (!is_string($appVerdict) || !in_array($appVerdict, $this->policy->appRecognitionVerdicts, true)) {
            throw new IntegrityException(
                'app_not_recognized',
                sprintf('The app recognition verdict is %s.', is_string($appVerdict) ? $appVerdict : 'missing'),
            );
        }
        if (isset($app['packageName']) && $app['packageName'] !== $this->packageName) {
            throw new IntegrityException('package_mismatch', 'Play evaluated another package.');
        }
        if ($this->policy->certificateSha256Digests !== []) {
            $digests = self::strings($app['certificateSha256Digest'] ?? null);
            if (array_intersect($digests, $this->policy->certificateSha256Digests) === []) {
                throw new IntegrityException('certificate_mismatch', 'The app is not signed with an accepted certificate.');
            }
        }

        $device = self::strings(self::map($payload, 'deviceIntegrity')['deviceRecognitionVerdict'] ?? null);
        $missing = array_diff($this->policy->deviceLabels, $device);
        if ($missing !== []) {
            throw new IntegrityException(
                'device_integrity_failed',
                sprintf('The device verdict lacks %s.', implode(', ', $missing)),
            );
        }

        $licensing = self::map($payload, 'accountDetails')['appLicensingVerdict'] ?? null;
        $licensing = is_string($licensing) ? $licensing : null;
        if ($this->policy->appLicensingVerdicts !== null
            && ($licensing === null || !in_array($licensing, $this->policy->appLicensingVerdicts, true))
        ) {
            throw new IntegrityException(
                'app_not_licensed',
                sprintf('The licensing verdict is %s.', $licensing ?? 'missing'),
            );
        }

        $versionCode = $app['versionCode'] ?? null;
        return new PlayIntegrityVerdict(
            $appVerdict,
            $device,
            $licensing,
            is_string($versionCode) || is_int($versionCode) ? (string) $versionCode : null,
            $timestamp,
            $payload,
        );
    }

    /** @return array<string, mixed> The decoded `tokenPayloadExternal`. */
    private function decode(#[\SensitiveParameter] string $token): array
    {
        $accessToken = $this->tokens->token();
        try {
            $response = $this->http->request()
                ->withToken($accessToken)
                ->acceptJson()
                ->timeout(10)
                ->withoutRedirecting()
                ->asJson()
                ->post(self::ENDPOINT . $this->packageName . ':decodeIntegrityToken', ['integrityToken' => $token]);
        } catch (ConnectionException $failure) {
            throw new IntegrityException('play_unavailable', 'The Play Integrity API cannot be reached.', $failure);
        }
        if ($response->status() === 400) {
            // Google answers 400 for a token it cannot decrypt or verify, and for a replayed one.
            throw new IntegrityException('invalid_token', 'Google refused the integrity token (HTTP 400).');
        }
        if (!$response->successful()) {
            throw new IntegrityException(
                'play_unavailable',
                sprintf('The Play Integrity API answered HTTP %d.', $response->status()),
            );
        }
        $payload = $response->json('tokenPayloadExternal');
        if (!is_array($payload)) {
            throw new IntegrityException('play_unavailable', 'The Play Integrity API answered without a token payload.');
        }
        $keyed = [];
        foreach ($payload as $key => $value) {
            $keyed[(string) $key] = $value;
        }
        return $keyed;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<array-key, mixed>
     */
    private static function map(array $payload, string $key): array
    {
        $value = $payload[$key] ?? null;
        return is_array($value) ? $value : [];
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }
}
