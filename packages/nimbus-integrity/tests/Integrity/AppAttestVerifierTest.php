<?php

declare(strict_types=1);

namespace Nimbus\Tests\Integrity;

use AppAttest\AppId;
use AppAttest\CategoryPolicy;
use AppAttest\Environment;
use AppAttest\Testing\TestAuthority;
use AppAttest\ValidationCategory;
use AppAttest\Verifier;
use Nimbus\Integrity\AppAttestKey;
use Nimbus\Integrity\AppAttestKeysMigration;
use Nimbus\Integrity\AppAttestVerifier;
use Nimbus\Integrity\DatabaseAppAttestKeyStore;
use Nimbus\Integrity\IntegrityException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The real-device vector is fixtures/app-attest-ios27.json: an attestation and two assertions
 * that an iPhone on iOS 27.0.1 made with a key that never enrolled on any server (from
 * jewei/app-attest-php's spec/termakan-ios27-attestation.json, MIT, see
 * fixtures/LICENSE-app-attest-ios27). It follows the flow of pam-native-integrity: the app
 * attests with SHA-256 of the server's challenge and signs SHA-256 of each client data. (Apple's
 * own sample attestation passes the raw challenge text as the client data hash, so it cannot
 * come through attest(); jewei/app-attest-php's suite checks it.)
 */
#[CoversClass(AppAttestVerifier::class)]
#[CoversClass(DatabaseAppAttestKeyStore::class)]
#[CoversClass(AppAttestKeysMigration::class)]
#[CoversClass(AppAttestKey::class)]
final class AppAttestVerifierTest extends TestCase
{
    private ?IntegrityTestDatabase $database = null;

    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    public function testARealIphoneKeyIsAttestedAndItsAssertionsAreCheckedOnce(): void
    {
        $vector = self::vector();
        $store = $this->store();
        $verifier = new AppAttestVerifier(
            new Verifier(new AppId('4L4SS26L9J', 'com.jewei.termakan'), Environment::Production, CategoryPolicy::only(ValidationCategory::Development)),
            $store,
            static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-10-12T07:00:00Z'),
        );

        $key = $verifier->attest($vector['keyId'], $vector['attestation'], $vector['challenge']);
        self::assertSame($vector['keyId'], $key->keyId);
        self::assertSame(Environment::Production, $key->environment);
        self::assertStringStartsWith('-----BEGIN PUBLIC KEY-----', $key->publicKey);
        self::assertSame(0, $store->find($vector['keyId'])?->counter);

        [$first, $second] = $vector['assertions'];
        self::assertSame(1, $verifier->assert($vector['keyId'], $first['assertion'], $first['clientData'])->counter);
        self::assertSame(2, $verifier->assert($vector['keyId'], $second['assertion'], $second['clientData'])->counter);
        self::assertSame(2, $store->find($vector['keyId'])?->counter);

        // Replays: the same assertion again, and the older one after the newer one.
        self::assertRefused('counter_not_increased', fn () => $verifier->assert($vector['keyId'], $second['assertion'], $second['clientData']));
        self::assertRefused('counter_not_increased', fn () => $verifier->assert($vector['keyId'], $first['assertion'], $first['clientData']));
        // An assertion over other client data (a changed request body) does not verify.
        self::assertRefused('invalid_signature', fn () => $verifier->assert($vector['keyId'], $second['assertion'], '{"fixture":"changed"}'));
        // A key is attested once: a second attestation of the same key (another account) is refused.
        self::assertRefused('key_already_attested', fn () => $verifier->attest($vector['keyId'], $vector['attestation'], $vector['challenge']));
    }

    public function testAnAttestationForAnotherChallengeOrKeyIsRefused(): void
    {
        $vector = self::vector();
        $verifier = new AppAttestVerifier(
            new Verifier(new AppId('4L4SS26L9J', 'com.jewei.termakan'), Environment::Production, CategoryPolicy::any()),
            $this->store(),
            static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-10-12T07:00:00Z'),
        );

        self::assertRefused('nonce_mismatch', fn () => $verifier->attest($vector['keyId'], $vector['attestation'], 'another challenge'));
        self::assertRefused('key_id_mismatch', fn () => $verifier->attest(base64_encode(hash('sha256', 'another key', true)), $vector['attestation'], $vector['challenge']));
        self::assertRefused('malformed_input', fn () => $verifier->attest('not base64!', $vector['attestation'], $vector['challenge']));
        self::assertRefused('malformed_input', fn () => $verifier->attest($vector['keyId'], '', $vector['challenge']));
        self::assertRefused('unknown_key', fn () => $verifier->assert($vector['keyId'], $vector['assertions'][0]['assertion'], $vector['assertions'][0]['clientData']));
    }

    public function testTheAppIdTheCategoryAndTheEnvironmentAreEnforced(): void
    {
        $appId = new AppId('ABCDE12345', 'com.example.pam');
        $authority = TestAuthority::create();
        $store = $this->store();
        $production = new AppAttestVerifier(
            new Verifier($appId, Environment::Production, CategoryPolicy::onlyOrMissing(ValidationCategory::AppStore, ValidationCategory::TestFlight), $authority->rootPem()),
            $store,
        );

        $device = $authority->device($appId, Environment::Production, ValidationCategory::TestFlight);
        $production->attest(base64_encode($device->keyId), base64_encode($device->attest(hash('sha256', 'challenge', true))), 'challenge');
        self::assertSame(1, $production->assert(base64_encode($device->keyId), base64_encode($device->assert('body')), 'body')->counter);

        $development = $authority->device($appId, Environment::Development, ValidationCategory::Development);
        self::assertRefused('environment_mismatch', fn () => $production->attest(
            base64_encode($development->keyId),
            base64_encode($development->attest(hash('sha256', 'challenge', true))),
            'challenge',
        ));

        $xcode = $authority->device($appId, Environment::Production, ValidationCategory::Development);
        self::assertRefused('category_not_allowed', fn () => $production->attest(
            base64_encode($xcode->keyId),
            base64_encode($xcode->attest(hash('sha256', 'challenge', true))),
            'challenge',
        ));

        $otherApp = $authority->device(new AppId('ABCDE12345', 'com.attacker.app'), Environment::Production, ValidationCategory::AppStore);
        self::assertRefused('app_id_mismatch', fn () => $production->attest(
            base64_encode($otherApp->keyId),
            base64_encode($otherApp->attest(hash('sha256', 'challenge', true))),
            'challenge',
        ));
        self::assertNull($store->find(base64_encode($otherApp->keyId)), 'a refused key is not stored');
    }

    public function testTheCounterMovesOnlyFromTheValueThatWasRead(): void
    {
        $store = $this->store();
        $key = new AppAttestKey(base64_encode(str_repeat("\1", 32)), 'pem', Environment::Production);
        self::assertTrue($store->add($key));
        self::assertFalse($store->add($key));

        // Two requests read counter 0; the first moves it to 1, the second (to 2) loses.
        self::assertTrue($store->advanceCounter($key->keyId, 0, 1));
        self::assertFalse($store->advanceCounter($key->keyId, 0, 2));
        self::assertSame(1, $store->find($key->keyId)?->counter);
        self::assertFalse($store->advanceCounter(base64_encode(str_repeat("\2", 32)), 0, 1));
    }

    private function store(): DatabaseAppAttestKeyStore
    {
        $this->database ??= IntegrityTestDatabase::create();
        return new DatabaseAppAttestKeyStore($this->database->databases);
    }

    /**
     * @return array{keyId: string, attestation: string, challenge: string, assertions: array{array{assertion: string, clientData: string}, array{assertion: string, clientData: string}}}
     */
    private static function vector(): array
    {
        $json = file_get_contents(__DIR__ . '/fixtures/app-attest-ios27.json');
        self::assertIsString($json);
        /** @var array{keyId: string, attestation: string, challenge: string, assertions: array{array{assertion: string, clientData: string}, array{assertion: string, clientData: string}}} $vector */
        $vector = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        return $vector;
    }

    private static function assertRefused(string $reason, \Closure $call): void
    {
        try {
            $call();
        } catch (IntegrityException $refusal) {
            self::assertSame($reason, $refusal->reason, $refusal->getMessage());
            return;
        }
        self::fail("Expected a refusal with {$reason}.");
    }
}
