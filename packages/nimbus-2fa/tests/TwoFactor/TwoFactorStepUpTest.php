<?php

declare(strict_types=1);

namespace Nimbus\Tests\TwoFactor;

use Nimbus\App;
use Nimbus\Auth\AuthRoutes;
use Nimbus\Auth\LoginTokenIssuer;
use Nimbus\Auth\TokenPrincipal;
use Nimbus\RateLimit\MemoryRateLimitStore;
use Nimbus\Security\Crypt;
use Nimbus\Testing\TestClient;
use Nimbus\TwoFactor\Passkeys;
use Nimbus\TwoFactor\TwoFactor;
use Nimbus\TwoFactor\TwoFactorLogin;
use Nimbus\TwoFactor\TwoFactorRoutes;
use Nimbus\TwoFactor\TwoFactorStore;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Changing the second factors of a subject that has one needs a current factor
 * (push-in/pam-team#68): a TOTP code, a recovery code, or a step-up token from a
 * passkey assertion, single use, bound to the subject and the action, valid 5 minutes.
 */
#[CoversClass(TwoFactorRoutes::class)]
final class TwoFactorStepUpTest extends TestCase
{
    private TwoFactorTestDatabase $database;

    private int $now = 1_800_000_000;

    private TwoFactorStore $store;

    private TwoFactor $twoFactor;

    private Passkeys $passkeys;

    private TwoFactorLogin $login;

    private SoftwareAuthenticator $authenticator;

    protected function setUp(): void
    {
        $this->database = TwoFactorTestDatabase::create();
        $this->store = new TwoFactorStore($this->database->databases, clock: fn (): int => $this->now);
        $this->twoFactor = new TwoFactor($this->store, new Crypt(random_bytes(32)), 'Acme');
        $this->passkeys = new Passkeys($this->store, 'Acme', 'example.test', ['https://example.test']);
        $this->login = new TwoFactorLogin(new StepUpTokenIssuer(), $this->twoFactor, $this->passkeys);
        $this->authenticator = new SoftwareAuthenticator('example.test', 'https://example.test');
    }

    protected function tearDown(): void
    {
        $this->database->drop();
    }

    public function testAPasskeyOnlySubjectChangesFactorsOnlyWithAStepUpOfThatAction(): void
    {
        $manager = $this->manager('user:7');
        // The first factor is free.
        $id = $this->addPasskey($manager, []);

        // Without a current factor nothing changes.
        $manager->deleteJson('/auth/two-factor/passkeys/' . $id)->assertForbidden();
        $manager->postJson('/auth/two-factor/passkeys/options')->assertForbidden();
        $manager->postJson('/auth/two-factor/totp')->assertForbidden();
        self::assertTrue($this->passkeys->has('user:7'));
        self::assertSame([], $this->store->db()->select(['subject'])->from('two_factor_credentials')->fetchAll(), 'no TOTP enrollment started');
        self::assertSame(0, $this->challenges('passkey-register'), 'no registration ceremony started');

        // A step-up for adding does not remove, and a step-up is spent once.
        $add = $this->stepUp($manager, TwoFactorRoutes::ACTION_PASSKEY_ADD);
        $manager->deleteJson('/auth/two-factor/passkeys/' . $id, ['step_up_token' => $add])->assertForbidden();
        $manager->postJson('/auth/two-factor/passkeys/options', ['step_up_token' => $add])->assertOk();
        $manager->postJson('/auth/two-factor/passkeys/options', ['step_up_token' => $add])->assertForbidden();

        // A step-up expires after 5 minutes.
        $late = $this->stepUp($manager, TwoFactorRoutes::ACTION_PASSKEY_REMOVE);
        $this->now += TwoFactorRoutes::STEP_UP_SECONDS + 1;
        $manager->deleteJson('/auth/two-factor/passkeys/' . $id, ['step_up_token' => $late])->assertForbidden();
        self::assertTrue($this->passkeys->has('user:7'));

        $enroll = $this->stepUp($manager, TwoFactorRoutes::ACTION_TOTP_ENROLL);
        $manager->postJson('/auth/two-factor/totp', ['step_up_token' => $enroll])->assertStatus(201);

        $remove = $this->stepUp($manager, TwoFactorRoutes::ACTION_PASSKEY_REMOVE);
        $manager->deleteJson('/auth/two-factor/passkeys/' . $id, ['step_up_token' => $remove])->assertNoContent();
        self::assertFalse($this->passkeys->has('user:7'));
    }

    public function testAStepUpBelongsToItsSubjectAndNeedsAValidAssertion(): void
    {
        $owner = $this->manager('user:9');
        $id = $this->addPasskey($owner, []);
        $token = $this->stepUp($owner, TwoFactorRoutes::ACTION_PASSKEY_REMOVE);

        // Another subject with a factor cannot spend it.
        $other = $this->manager('user:10');
        $this->addPasskey($other, [], new SoftwareAuthenticator('example.test', 'https://example.test'));
        $other->postJson('/auth/two-factor/passkeys/options', ['step_up_token' => $token])->assertForbidden();
        $other->deleteJson('/auth/two-factor/passkeys/' . $id, ['step_up_token' => $token])->assertForbidden();

        $options = $owner->postJson('/auth/two-factor/step-up/options', ['action' => TwoFactorRoutes::ACTION_PASSKEY_ADD])
            ->assertOk()->assertHeader('cache-control', 'no-store');
        $request = $options->json('options');
        self::assertIsArray($request);
        $phishing = new SoftwareAuthenticator('example.test', 'https://evil.test');
        $owner->postJson('/auth/two-factor/step-up', [
            'action' => TwoFactorRoutes::ACTION_PASSKEY_ADD,
            'token' => $options->json('token'),
            'credential' => $phishing->get($request, $this->authenticator->credentialId),
        ])->assertUnprocessableEntity()->assertJsonValidationErrors('credential');
        $owner->postJson('/auth/two-factor/step-up/options', ['action' => 'totp.disable'])
            ->assertUnprocessableEntity()->assertJsonValidationErrors('action');
        $this->manager('user:11')->postJson('/auth/two-factor/step-up/options', ['action' => TwoFactorRoutes::ACTION_PASSKEY_ADD])
            ->assertNotFound();

        $owner->deleteJson('/auth/two-factor/passkeys/' . $id, ['step_up_token' => $token])->assertNoContent();
    }

    public function testATotpSubjectChangesFactorsWithACodeOrARecoveryCode(): void
    {
        $manager = $this->manager('user:8');
        $secret = $manager->postJson('/auth/two-factor/totp')->assertStatus(201)->json('secret');
        self::assertIsString($secret);
        $codes = $manager->postJson('/auth/two-factor/totp/confirm', ['code' => $this->codeFor($secret)])->assertOk()->json('recovery_codes');
        self::assertIsArray($codes);
        self::assertIsString($codes[0]);

        $manager->postJson('/auth/two-factor/passkeys/options')->assertForbidden();
        $manager->postJson('/auth/two-factor/passkeys/options', ['code' => '000000'])
            ->assertUnprocessableEntity()->assertJsonValidationErrors('code');
        $this->now += 30;
        $id = $this->addPasskey($manager, ['code' => $this->codeFor($secret)]);

        $manager->deleteJson('/auth/two-factor/passkeys/' . $id, ['recovery_code' => 'XXXX-XXXX'])
            ->assertUnprocessableEntity()->assertJsonValidationErrors('recovery_code');
        $before = $this->twoFactor->remainingRecoveryCodes('user:8');
        $manager->deleteJson('/auth/two-factor/passkeys/' . $id, ['recovery_code' => $codes[0]])->assertNoContent();
        self::assertSame($before - 1, $this->twoFactor->remainingRecoveryCodes('user:8'), 'the recovery code is spent');
        self::assertFalse($this->passkeys->has('user:8'));
    }

    public function testWrongCodesLockFactorChangesToo(): void
    {
        $manager = $this->manager('user:12');
        $secret = $manager->postJson('/auth/two-factor/totp')->assertStatus(201)->json('secret');
        self::assertIsString($secret);
        $manager->postJson('/auth/two-factor/totp/confirm', ['code' => $this->codeFor($secret)])->assertOk();
        // TwoFactor locks after 10 wrong codes by default, counting the ones sent here.
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $manager->postJson('/auth/two-factor/passkeys/options', ['code' => '000000']);
        }
        $this->now += 30;
        $manager->postJson('/auth/two-factor/passkeys/options', ['code' => $this->codeFor($secret)])
            ->assertStatus(429)
            ->assertHeader('retry-after', '870');
    }

    public function testTheUnsafeOptionRestoresTheBehaviourOfEarlierReleases(): void
    {
        $routes = (new TwoFactorRoutes($this->login))->allowFactorChangesWithoutCurrentFactor();
        $manager = $this->manager('user:13', $routes);
        $id = $this->addPasskey($manager, []);
        $this->addPasskey($manager, [], new SoftwareAuthenticator('example.test', 'https://example.test'));
        $manager->postJson('/auth/two-factor/totp')->assertStatus(201);
        $manager->deleteJson('/auth/two-factor/passkeys/' . $id)->assertNoContent();
    }

    public function testACodeSpentOnOneChangeCannotBeReplayedOnAnother(): void
    {
        $manager = $this->manager('user:14');
        $secret = $manager->postJson('/auth/two-factor/totp')->assertStatus(201)->json('secret');
        self::assertIsString($secret);
        $manager->postJson('/auth/two-factor/totp/confirm', ['code' => $this->codeFor($secret)])->assertOk();
        $this->now += 30;
        $code = $this->codeFor($secret);
        $id = $this->addPasskey($manager, ['code' => $code]);

        // Same time step: the code that added the passkey does not remove it.
        $manager->deleteJson('/auth/two-factor/passkeys/' . $id, ['code' => $code])
            ->assertUnprocessableEntity()->assertJsonValidationErrors('code');
        self::assertTrue($this->passkeys->has('user:14'));
    }

    public function testAStepUpTokenIsNotALoginChallengeToken(): void
    {
        $manager = $this->manager('user:15');
        $secret = $manager->postJson('/auth/two-factor/totp')->assertStatus(201)->json('secret');
        self::assertIsString($secret);
        $codes = $manager->postJson('/auth/two-factor/totp/confirm', ['code' => $this->codeFor($secret)])->assertOk()->json('recovery_codes');
        self::assertIsArray($codes);
        $this->now += 30;
        $this->addPasskey($manager, ['code' => $this->codeFor($secret)]);
        $this->now += 30;
        $token = $this->stepUp($manager, TwoFactorRoutes::ACTION_PASSKEY_ADD);

        $app = new App(discoverPackages: false);
        (new AuthRoutes(throttleStore: new MemoryRateLimitStore(), throttleBurst: 1_000, extensions: [new TwoFactorRoutes($this->login)]))
            ->register($app, '/auth');
        $anonymous = new TestClient($app);
        $anonymous->postJson('/auth/two-factor/challenge', ['challenge_token' => $token, 'code' => $this->codeFor($secret)])
            ->assertStatus(401);
        $anonymous->postJson('/auth/two-factor/challenge', ['challenge_token' => $token, 'recovery_code' => $codes[0]])
            ->assertStatus(401);
        $anonymous->postJson('/auth/two-factor/passkey/options', ['challenge_token' => $token])->assertStatus(401);

        // Those lookups did not spend it.
        $manager->postJson('/auth/two-factor/passkeys/options', ['step_up_token' => $token])->assertOk();
    }

    public function testFactorFieldsOfTheWrongTypeAreRejected(): void
    {
        $manager = $this->manager('user:16');
        $secret = $manager->postJson('/auth/two-factor/totp')->assertStatus(201)->json('secret');
        self::assertIsString($secret);
        $manager->postJson('/auth/two-factor/totp/confirm', ['code' => $this->codeFor($secret)])->assertOk();
        $invalid = [
            ['code' => ['123456']], ['code' => 123456], ['code' => str_repeat('1', 17)],
            ['recovery_code' => ['x']], ['step_up_token' => 42], ['step_up_token' => str_repeat('a', 65)],
        ];
        foreach ($invalid as $payload) {
            $manager->postJson('/auth/two-factor/passkeys/options', $payload)->assertUnprocessableEntity();
        }
        foreach ([['action' => ['passkey.add']], ['action' => 'PASSKEY.ADD'], ['action' => ''], []] as $payload) {
            $manager->postJson('/auth/two-factor/step-up/options', $payload)
                ->assertUnprocessableEntity()->assertJsonValidationErrors('action');
        }
        $manager->postJson('/auth/two-factor/passkeys/options', ['step_up_token' => bin2hex(random_bytes(32))])->assertForbidden();
        self::assertSame(0, $this->challenges('passkey-register'), 'no registration ceremony started');
    }

    private function manager(string $subject, ?TwoFactorRoutes $routes = null): TestClient
    {
        $app = new App(discoverPackages: false);
        (new AuthRoutes(throttleStore: new MemoryRateLimitStore(), throttleBurst: 1_000, extensions: [$routes ?? new TwoFactorRoutes($this->login)]))
            ->register($app, '/auth');
        return (new TestClient($app))->actingAs(new TokenPrincipal($subject, ['*'], 'jti'));
    }

    /** @param array<string, string> $factor */
    private function addPasskey(TestClient $manager, array $factor, ?SoftwareAuthenticator $authenticator = null): string
    {
        $options = $manager->postJson('/auth/two-factor/passkeys/options', $factor)->assertOk();
        $creation = $options->json('options');
        self::assertIsArray($creation);
        $id = $manager->postJson('/auth/two-factor/passkeys', [
            'token' => $options->json('token'),
            'credential' => json_decode(($authenticator ?? $this->authenticator)->create($creation), true),
        ])->assertStatus(201)->json('id');
        self::assertIsString($id);
        return $id;
    }

    private function stepUp(TestClient $manager, string $action): string
    {
        $options = $manager->postJson('/auth/two-factor/step-up/options', ['action' => $action])->assertOk();
        $request = $options->json('options');
        self::assertIsArray($request);
        $token = $manager->postJson('/auth/two-factor/step-up', [
            'action' => $action,
            'token' => $options->json('token'),
            'credential' => $this->authenticator->get($request),
        ])->assertOk()->assertJsonPath('action', $action)->assertJsonPath('expires_in', TwoFactorRoutes::STEP_UP_SECONDS)
            ->assertHeader('cache-control', 'no-store')->json('step_up_token');
        self::assertIsString($token);
        return $token;
    }

    private function challenges(string $purpose): int
    {
        return count($this->store->db()->select(['id'])->from('two_factor_challenges')->where('purpose', $purpose)->fetchAll());
    }

    private function codeFor(string $secret, int $offset = 0): string
    {
        return TOTP::createFromSecret($secret, new \Nimbus\TwoFactor\UnixClock($this->store))->at($this->now + $offset);
    }
}

final class StepUpTokenIssuer implements LoginTokenIssuer
{
    public function issueLoginToken(string $subject, array $abilities = ['*']): array
    {
        return ['access_token' => 'token:' . $subject, 'scope' => implode(' ', $abilities)];
    }
}
