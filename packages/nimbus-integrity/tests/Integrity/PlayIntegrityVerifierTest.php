<?php

declare(strict_types=1);

namespace Nimbus\Tests\Integrity;

use Nimbus\Http\Client\Factory;
use Nimbus\Http\Client\Http;
use Nimbus\Http\Client\HttpFake;
use Nimbus\Http\Client\OutgoingRequest;
use Nimbus\Integrity\GoogleAccessTokens;
use Nimbus\Integrity\IntegrityException;
use Nimbus\Integrity\PlayIntegrityPolicy;
use Nimbus\Integrity\PlayIntegrityVerifier;
use Nimbus\Integrity\ServiceAccount;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Google's answers are recorded from the shape of the `decodeIntegrityToken` response in
 * https://developer.android.com/google/play/integrity/verdicts (fixtures/play-integrity-verdict.json),
 * changed one field at a time.
 */
#[CoversClass(PlayIntegrityVerifier::class)]
#[CoversClass(PlayIntegrityPolicy::class)]
#[CoversClass(GoogleAccessTokens::class)]
#[CoversClass(ServiceAccount::class)]
final class PlayIntegrityVerifierTest extends TestCase
{
    public const string PACKAGE = 'com.example.pam';

    public const string TOKEN = 'eyJhbGciOiJBMjU2S1ciLCJlbmMiOiJBMjU2R0NNIn0.Zm9v.YmFy.YmF6.cXV4';

    private const string BODY = '{"amount":1500,"nonce":"n0nce"}';

    private static ?string $privateKey = null;

    private int $now = 1_800_000_000;

    public static function privateKey(): string
    {
        if (self::$privateKey === null) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            self::assertNotFalse($key);
            self::assertTrue(openssl_pkey_export($key, $pem));
            self::$privateKey = $pem;
        }
        return self::$privateKey;
    }

    /**
     * The decoded verdict of fixtures/play-integrity-verdict.json for `$requestHash` at `$timestamp`,
     * with `$change` applied to `tokenPayloadExternal`.
     *
     * @param (\Closure(array<string, mixed>): array<string, mixed>)|null $change
     * @return array<string, mixed>
     */
    public static function verdict(string $requestHash, int $timestampMillis, ?\Closure $change = null): array
    {
        $json = file_get_contents(__DIR__ . '/fixtures/play-integrity-verdict.json');
        self::assertIsString($json);
        $json = str_replace(['REQUEST_HASH', 'TIMESTAMP_MILLIS'], [$requestHash, (string) $timestampMillis], $json);
        $verdict = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($verdict);
        /** @var array<string, mixed> $payload */
        $payload = $verdict['tokenPayloadExternal'];
        return ['tokenPayloadExternal' => $change === null ? $payload : $change($payload)];
    }

    public static function requestHash(string $body = self::BODY): string
    {
        return base64_encode(hash('sha256', $body, true));
    }

    public function testAVerdictThatPassesThePolicyIsReturned(): void
    {
        [$verifier, $fake] = $this->verifier(self::verdict(self::requestHash(), $this->now * 1000 - 2_000));

        $verdict = $verifier->verify(self::TOKEN, self::requestHash());

        self::assertSame('PLAY_RECOGNIZED', $verdict->appRecognitionVerdict);
        self::assertSame(['MEETS_BASIC_INTEGRITY', 'MEETS_DEVICE_INTEGRITY'], $verdict->deviceRecognitionVerdict);
        self::assertSame('LICENSED', $verdict->appLicensingVerdict);
        self::assertSame('42', $verdict->versionCode);
        self::assertSame($this->now * 1000 - 2_000, $verdict->timestampMillis);
        self::assertArrayHasKey('environmentDetails', $verdict->payload);

        $fake->assertSent(static fn (OutgoingRequest $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://playintegrity.googleapis.com/v1/com.example.pam:decodeIntegrityToken'
            && $request->header('authorization') === 'Bearer ya29.test-access-token'
            && $request->data() === ['integrityToken' => self::TOKEN]);
    }

    /** @return iterable<string, array{\Closure(array<string, mixed>): array<string, mixed>, string}> */
    public static function refusedVerdicts(): iterable
    {
        yield 'another package asked for the token' => [
            static fn (array $p): array => self::with($p, 'requestDetails', 'requestPackageName', 'com.attacker.app'),
            'package_mismatch',
        ];
        yield 'Play evaluated another package' => [
            static fn (array $p): array => self::with($p, 'appIntegrity', 'packageName', 'com.attacker.app'),
            'package_mismatch',
        ];
        yield 'the token was made for another request' => [
            static fn (array $p): array => self::with($p, 'requestDetails', 'requestHash', self::requestHash('{"amount":1}')),
            'request_hash_mismatch',
        ];
        yield 'no request hash nor nonce' => [
            static fn (array $p): array => self::without($p, 'requestDetails', 'requestHash'),
            'request_hash_mismatch',
        ];
        yield 'the token is six minutes old' => [
            static fn (array $p): array => self::with($p, 'requestDetails', 'timestampMillis', (string) ((1_800_000_000 - 360) * 1000)),
            'stale_token',
        ];
        yield 'the token is from two minutes ahead' => [
            static fn (array $p): array => self::with($p, 'requestDetails', 'timestampMillis', (string) ((1_800_000_000 + 120) * 1000)),
            'stale_token',
        ];
        yield 'no timestamp' => [
            static fn (array $p): array => self::without($p, 'requestDetails', 'timestampMillis'),
            'stale_token',
        ];
        yield 'a build that Play does not know' => [
            static fn (array $p): array => self::with($p, 'appIntegrity', 'appRecognitionVerdict', 'UNRECOGNIZED_VERSION'),
            'app_not_recognized',
        ];
        yield 'an app that Play did not evaluate' => [
            static fn (array $p): array => self::without($p, 'appIntegrity', 'appRecognitionVerdict'),
            'app_not_recognized',
        ];
        yield 'a device without MEETS_DEVICE_INTEGRITY' => [
            static fn (array $p): array => self::with($p, 'deviceIntegrity', 'deviceRecognitionVerdict', ['MEETS_BASIC_INTEGRITY']),
            'device_integrity_failed',
        ];
        yield 'a device with no label at all' => [
            static fn (array $p): array => self::without($p, 'deviceIntegrity', 'deviceRecognitionVerdict'),
            'device_integrity_failed',
        ];
    }

    /** @param \Closure(array<string, mixed>): array<string, mixed> $change */
    #[DataProvider('refusedVerdicts')]
    public function testAVerdictThatFailsAnyCheckIsRefused(\Closure $change, string $reason): void
    {
        [$verifier] = $this->verifier(self::verdict(self::requestHash(), $this->now * 1000, $change));

        $this->expectRefusal($reason, fn () => $verifier->verify(self::TOKEN, self::requestHash()));
    }

    public function testAClassicRequestIsBoundByItsNonce(): void
    {
        $change = static fn (array $p): array => self::with(self::without($p, 'requestDetails', 'requestHash'), 'requestDetails', 'nonce', 'bm9uY2U');
        [$verifier] = $this->verifier(self::verdict('', $this->now * 1000, $change));

        self::assertSame('PLAY_RECOGNIZED', $verifier->verify(self::TOKEN, 'bm9uY2U')->appRecognitionVerdict);
    }

    public function testThePolicyDecidesLicensingCertificatesAndStrongerDevices(): void
    {
        $unlicensed = self::verdict(self::requestHash(), $this->now * 1000, static fn (array $p): array => self::with($p, 'accountDetails', 'appLicensingVerdict', 'UNLICENSED'));
        [$verifier] = $this->verifier($unlicensed);
        self::assertSame('UNLICENSED', $verifier->verify(self::TOKEN, self::requestHash())->appLicensingVerdict, 'the default does not check licensing');

        [$verifier] = $this->verifier($unlicensed, new PlayIntegrityPolicy(appLicensingVerdicts: ['LICENSED']));
        $this->expectRefusal('app_not_licensed', fn () => $verifier->verify(self::TOKEN, self::requestHash()));

        $verdict = self::verdict(self::requestHash(), $this->now * 1000);
        [$verifier] = $this->verifier($verdict, new PlayIntegrityPolicy(certificateSha256Digests: ['another-digest']));
        $this->expectRefusal('certificate_mismatch', fn () => $verifier->verify(self::TOKEN, self::requestHash()));
        [$verifier] = $this->verifier($verdict, new PlayIntegrityPolicy(certificateSha256Digests: ['another-digest', '6a6a1474b5cbbb2b1aa57e0bc3']));
        self::assertSame('PLAY_RECOGNIZED', $verifier->verify(self::TOKEN, self::requestHash())->appRecognitionVerdict);

        [$verifier] = $this->verifier($verdict, new PlayIntegrityPolicy(deviceLabels: ['MEETS_DEVICE_INTEGRITY', 'MEETS_STRONG_INTEGRITY']));
        $this->expectRefusal('device_integrity_failed', fn () => $verifier->verify(self::TOKEN, self::requestHash()));

        $sideloaded = self::verdict(self::requestHash(), $this->now * 1000, static fn (array $p): array => self::with($p, 'appIntegrity', 'appRecognitionVerdict', 'UNRECOGNIZED_VERSION'));
        [$verifier] = $this->verifier($sideloaded, new PlayIntegrityPolicy(appRecognitionVerdicts: ['PLAY_RECOGNIZED', 'UNRECOGNIZED_VERSION']));
        self::assertSame('UNRECOGNIZED_VERSION', $verifier->verify(self::TOKEN, self::requestHash())->appRecognitionVerdict);
    }

    public function testGoogleErrorsFailClosed(): void
    {
        [$verifier] = $this->verifier(Http::response(['error' => ['status' => 'INVALID_ARGUMENT']], 400));
        $this->expectRefusal('invalid_token', fn () => $verifier->verify(self::TOKEN, self::requestHash()));

        [$verifier] = $this->verifier(Http::response(['error' => ['status' => 'UNAVAILABLE']], 503));
        $this->expectRefusal('play_unavailable', fn () => $verifier->verify(self::TOKEN, self::requestHash()));

        [$verifier] = $this->verifier(Http::response(['error' => ['status' => 'PERMISSION_DENIED']], 403));
        $this->expectRefusal('play_unavailable', fn () => $verifier->verify(self::TOKEN, self::requestHash()));

        [$verifier] = $this->verifier(Http::failedConnection());
        $this->expectRefusal('play_unavailable', fn () => $verifier->verify(self::TOKEN, self::requestHash()));

        [$verifier] = $this->verifier(Http::response('{"unexpected":true}'));
        $this->expectRefusal('play_unavailable', fn () => $verifier->verify(self::TOKEN, self::requestHash()));

        [$verifier] = $this->verifier(self::verdict(self::requestHash(), $this->now * 1000), token: Http::response(['error' => 'invalid_grant'], 400));
        $this->expectRefusal('google_auth_failed', fn () => $verifier->verify(self::TOKEN, self::requestHash()));
    }

    public function testAMalformedTokenNeverReachesGoogle(): void
    {
        [$verifier, $fake] = $this->verifier(self::verdict(self::requestHash(), $this->now * 1000));
        foreach (['', 'not a token', str_repeat('a', 16385), "abc\n"] as $token) {
            $this->expectRefusal('malformed_token', fn () => $verifier->verify($token, self::requestHash()));
        }
        $fake->assertNothingSent();
    }

    public function testTheServiceAccountSignsAJwtAndItsAccessTokenIsReused(): void
    {
        [$verifier, $fake] = $this->verifier(fn (): \Nimbus\Http\Client\Response => Http::response(self::verdict(self::requestHash(), $this->now * 1000)));
        $verifier->verify(self::TOKEN, self::requestHash());
        $verifier->verify(self::TOKEN, self::requestHash());

        $grants = $fake->recorded(static fn (OutgoingRequest $request): bool => $request->url() === ServiceAccount::TOKEN_URI);
        self::assertCount(1, $grants, 'one access token for both calls');
        [$grant] = $grants[0];
        self::assertSame('application/x-www-form-urlencoded', $grant->header('content-type'));
        parse_str($grant->body(), $form);
        self::assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $form['grant_type'] ?? null);
        $assertion = $form['assertion'] ?? null;
        self::assertIsString($assertion);

        [$header, $claims, $signature] = explode('.', $assertion);
        $decode = static fn (string $segment): string => (string) base64_decode(strtr($segment, '-_', '+/'), true);
        self::assertSame(['alg' => 'RS256', 'typ' => 'JWT'], json_decode($decode($header), true));
        self::assertSame([
            'iss' => 'verifier@example-project.iam.gserviceaccount.com',
            'scope' => 'https://www.googleapis.com/auth/playintegrity',
            'aud' => ServiceAccount::TOKEN_URI,
            'iat' => $this->now,
            'exp' => $this->now + 3600,
        ], json_decode($decode($claims), true));
        $public = openssl_pkey_get_details(openssl_pkey_get_private(self::privateKey()) ?: throw new \LogicException())['key'] ?? null;
        self::assertIsString($public);
        self::assertSame(1, openssl_verify("{$header}.{$claims}", $decode($signature), $public, OPENSSL_ALGO_SHA256));

        // A minute before it expires, the access token is renewed.
        $this->now += 3600 - 59;
        $verifier->verify(self::TOKEN, self::requestHash());
        self::assertCount(2, $fake->recorded(static fn (OutgoingRequest $request): bool => $request->url() === ServiceAccount::TOKEN_URI));
    }

    public function testAServiceAccountKeyIsReadStrictlyAndNeverDumped(): void
    {
        $account = ServiceAccount::fromJson(self::serviceAccountJson());
        self::assertSame('verifier@example-project.iam.gserviceaccount.com', $account->clientEmail);
        self::assertStringNotContainsString('PRIVATE KEY', print_r($account, true));
        self::assertStringNotContainsString('PRIVATE KEY', var_export(['dump' => (array) $account->__debugInfo()], true));

        foreach ([
            '{',
            '{"type":"authorized_user"}',
            '{"type":"service_account","client_email":"a@b"}',
            '{"type":"service_account","client_email":"a@b","private_key":"k","token_uri":"http://oauth2.example/token"}',
        ] as $json) {
            try {
                ServiceAccount::fromJson($json);
                self::fail('accepted ' . $json);
            } catch (\InvalidArgumentException $refusal) {
                self::assertStringNotContainsString('"k"', $refusal->getMessage());
            }
        }
    }

    public function testANonRsaKeyCannotSign(): void
    {
        $ec = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($ec);
        self::assertTrue(openssl_pkey_export($ec, $pem));
        $http = new Factory();
        $http->fake(['*' => ['access_token' => 'x']]);
        $tokens = new GoogleAccessTokens(new ServiceAccount('a@b', $pem), $http);

        $this->expectRefusal('google_auth_failed', $tokens->token(...));
    }

    public static function serviceAccountJson(): string
    {
        return json_encode([
            'type' => 'service_account',
            'project_id' => 'example-project',
            'private_key_id' => 'abc123',
            'private_key' => self::privateKey(),
            'client_email' => 'verifier@example-project.iam.gserviceaccount.com',
            'token_uri' => ServiceAccount::TOKEN_URI,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * A verifier whose Google answers `$decode` (and `$token` at the token URI).
     *
     * @param array<array-key, mixed>|\Nimbus\Http\Client\Response|\Nimbus\Http\Client\ConnectionException|\Closure $decode
     * @param array<array-key, mixed>|\Nimbus\Http\Client\Response|null $token
     * @return array{PlayIntegrityVerifier, HttpFake}
     */
    private function verifier(
        array|\Nimbus\Http\Client\Response|\Nimbus\Http\Client\ConnectionException|\Closure $decode,
        PlayIntegrityPolicy $policy = new PlayIntegrityPolicy(),
        array|\Nimbus\Http\Client\Response|null $token = null,
    ): array {
        $http = new Factory();
        $fake = $http->fake([
            'oauth2.googleapis.com/token' => $token ?? ['access_token' => 'ya29.test-access-token', 'expires_in' => 3599, 'token_type' => 'Bearer'],
            'playintegrity.googleapis.com/*' => $decode,
        ])->preventStrayRequests();
        $clock = fn (): int => $this->now;
        $tokens = new GoogleAccessTokens(ServiceAccount::fromJson(self::serviceAccountJson()), $http, clock: $clock);
        return [new PlayIntegrityVerifier(self::PACKAGE, $tokens, $http, $policy, $clock), $fake];
    }

    private function expectRefusal(string $reason, \Closure $call): void
    {
        try {
            $call();
        } catch (IntegrityException $refusal) {
            self::assertSame($reason, $refusal->reason, $refusal->getMessage());
            self::assertStringNotContainsString(self::TOKEN, $refusal->getMessage());
            return;
        }
        self::fail("Expected a refusal with {$reason}.");
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function with(array $payload, string $section, string $field, mixed $value): array
    {
        $part = $payload[$section] ?? [];
        self::assertIsArray($part);
        $part[$field] = $value;
        $payload[$section] = $part;
        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function without(array $payload, string $section, string $field): array
    {
        $part = $payload[$section] ?? [];
        self::assertIsArray($part);
        unset($part[$field]);
        $payload[$section] = $part;
        return $payload;
    }
}
