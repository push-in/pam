<?php

declare(strict_types=1);

namespace Nimbus\Tests\TwoFactor;

use Nimbus\App;
use Nimbus\Auth\AuthRoutes;
use Nimbus\Auth\LoginTokenIssuer;
use Nimbus\Auth\TokenPrincipal;
use Nimbus\Http\HttpException;
use Nimbus\RateLimit\MemoryRateLimitStore;
use Nimbus\Security\Crypt;
use Nimbus\Http\ProblemCode;
use Nimbus\Testing\TestClient;
use Nimbus\TwoFactor\Passkeys;
use Nimbus\TwoFactor\TotpEnrollment;
use Nimbus\TwoFactor\TwoFactor;
use Nimbus\TwoFactor\TwoFactorLogin;
use Nimbus\TwoFactor\TwoFactorRoutes;
use Nimbus\TwoFactor\TwoFactorStore;
use Nimbus\Validation\ValidationException;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TwoFactor::class)]
#[CoversClass(TwoFactorLogin::class)]
#[CoversClass(TwoFactorRoutes::class)]
#[CoversClass(TwoFactorStore::class)]
#[CoversClass(TotpEnrollment::class)]
#[CoversClass(Passkeys::class)]
final class TwoFactorTest extends TestCase
{
    private TwoFactorTestDatabase $database;

    private int $now = 1_800_000_000;

    private TwoFactorStore $store;

    private TwoFactor $twoFactor;

    protected function setUp(): void
    {
        $this->database = TwoFactorTestDatabase::create();
        $this->store = new TwoFactorStore($this->database->databases, clock: fn (): int => $this->now);
        $this->twoFactor = new TwoFactor($this->store, new Crypt(random_bytes(32)), 'Acme');
    }

    protected function tearDown(): void
    {
        $this->database->drop();
    }

    public function testTotpEnrollmentReplayProtectionAndRecoveryCodes(): void
    {
        $enrollment = $this->twoFactor->enable('user:1', 'ada@example.com');
        self::assertStringStartsWith('otpauth://totp/Acme%3Aada%40example.com?', $enrollment->uri);
        self::assertStringContainsString('<svg', $enrollment->qrSvg());
        $stored = $this->store->db()->select(['totp_secret'])->from('two_factor_credentials')->fetchAll()[0] ?? [];
        self::assertIsArray($stored);
        self::assertIsString($stored['totp_secret']);
        self::assertStringStartsWith('v1.', $stored['totp_secret']);
        self::assertStringNotContainsString($enrollment->secret, $stored['totp_secret'], 'The secret is stored encrypted.');

        self::assertFalse($this->twoFactor->enabled('user:1'));
        self::assertFalse($this->twoFactor->verify('user:1', $this->code($enrollment)), 'Unconfirmed TOTP does not count.');
        self::assertNull($this->twoFactor->confirm('user:1', '000000'));
        $codes = $this->twoFactor->confirm('user:1', $this->code($enrollment));
        self::assertIsArray($codes);
        self::assertCount(8, $codes);
        self::assertMatchesRegularExpression('/^[A-Z2-9]{4}(-[A-Z2-9]{4}){3}$/D', $codes[0]);
        self::assertTrue($this->twoFactor->enabled('user:1'));

        $this->now += 30;
        $code = $this->code($enrollment);
        self::assertTrue($this->twoFactor->verify('user:1', $code));
        self::assertFalse($this->twoFactor->verify('user:1', $code), 'A code is accepted once.');
        self::assertFalse($this->twoFactor->verify('user:1', $this->code($enrollment, -30)), 'An earlier step is rejected after a later one.');
        $this->now += 30;
        self::assertTrue($this->twoFactor->verify('user:1', $this->code($enrollment, -30) === $code ? $this->code($enrollment) : $this->code($enrollment)));

        self::assertTrue($this->twoFactor->useRecoveryCode('user:1', strtolower(str_replace('-', '', $codes[0]))));
        self::assertFalse($this->twoFactor->useRecoveryCode('user:1', $codes[0]), 'A recovery code works once.');
        self::assertSame(7, $this->twoFactor->remainingRecoveryCodes('user:1'));
        $fresh = $this->twoFactor->regenerateRecoveryCodes('user:1');
        self::assertFalse($this->twoFactor->useRecoveryCode('user:1', $codes[1]));
        self::assertTrue($this->twoFactor->useRecoveryCode('user:1', $fresh[1]));

        try {
            $this->twoFactor->enable('user:1', 'again');
            self::fail('Enabling twice must fail.');
        } catch (\LogicException) {
        }
        $this->twoFactor->disable('user:1');
        self::assertFalse($this->twoFactor->enabled('user:1'));
    }

    public function testWrongCodesLockTheSubject(): void
    {
        $enrollment = $this->twoFactor->enable('user:2', 'grace@example.com');
        $this->twoFactor->confirm('user:2', $this->code($enrollment));
        $this->now += 30;
        for ($attempt = 0; $attempt < 10; $attempt++) {
            self::assertFalse($this->twoFactor->verify('user:2', '123456' === $this->code($enrollment) ? '654321' : '123456'));
        }
        self::assertSame($this->now + 900, $this->twoFactor->lockedUntil('user:2'));
        self::assertFalse($this->twoFactor->verify('user:2', $this->code($enrollment)), 'A right code does not pass while locked.');
        $this->now += 901;
        self::assertNull($this->twoFactor->lockedUntil('user:2'));
        self::assertTrue($this->twoFactor->verify('user:2', $this->code($enrollment)));
    }

    public function testALockedSubjectGets429WithRetryAfterOnTheLoginChallenge(): void
    {
        $login = new TwoFactorLogin(new FakeTokenIssuer(), $this->twoFactor, maxAttempts: 3);
        $app = new App(discoverPackages: false);
        (new AuthRoutes(throttleStore: new MemoryRateLimitStore(), throttleBurst: 1_000, extensions: [new TwoFactorRoutes($login)]))
            ->register($app, '/auth');
        $enrollment = $this->twoFactor->enable('user:9', 'user:9');
        self::assertIsArray($this->twoFactor->confirm('user:9', $this->code($enrollment)));
        $this->now += 30;
        for ($attempt = 0; $attempt < 10; $attempt++) {
            self::assertFalse($this->twoFactor->verify('user:9', '123456' === $this->code($enrollment) ? '654321' : '123456'));
        }
        $this->now += 100;
        $challenge = $login->issueLoginToken('user:9')['challenge_token'];
        self::assertIsString($challenge);

        (new TestClient($app))->postJson('/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => $this->code($enrollment)])
            ->assertStatus(429)
            ->assertHeader('retry-after', '800')
            ->assertJsonPath('code', ProblemCode::RateLimited->value);
        self::assertSame(0, $this->store->challenge('login', $challenge)['attempts'] ?? null, 'No attempt of the challenge is spent while locked.');
    }

    public function testLoginChallengeAndManagementRoutes(): void
    {
        $login = new TwoFactorLogin(new FakeTokenIssuer(), $this->twoFactor, maxAttempts: 3);
        $app = new App(discoverPackages: false);
        (new AuthRoutes(throttleStore: new MemoryRateLimitStore(), throttleBurst: 1_000, extensions: [new TwoFactorRoutes($login)]))
            ->register($app, '/auth');
        $client = new TestClient($app);

        self::assertSame(['access_token' => 'token:user:3', 'scope' => 'orders:read'], $login->issueLoginToken('user:3', ['orders:read']));

        $manager = (new TestClient($app))->actingAs(new TokenPrincipal('user:3', ['*'], 'jti'));
        $enrolled = $manager->postJson('/auth/two-factor/totp')->assertStatus(201);
        $secret = $enrolled->json('secret');
        self::assertIsString($secret);
        self::assertStringContainsString('<svg', (string) json_encode($enrolled->json('qr_svg')));
        $manager->postJson('/auth/two-factor/totp/confirm', ['code' => '000000'])->assertUnprocessableEntity();
        $codes = $manager->postJson('/auth/two-factor/totp/confirm', ['code' => $this->codeFor($secret)])->assertOk()->json('recovery_codes');
        self::assertIsArray($codes);
        $manager->postJson('/auth/two-factor/totp')->assertStatus(409);

        $first = $login->issueLoginToken('user:3', ['orders:read']);
        self::assertTrue($first['two_factor_required']);
        self::assertSame(['totp', 'recovery_code'], $first['methods']);
        self::assertArrayNotHasKey('access_token', $first);
        $challenge = $first['challenge_token'];
        $client->postJson('/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => '111111'])
            ->assertUnprocessableEntity()->assertJsonValidationErrors('code');
        $this->now += 30;
        $client->postJson('/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => $this->codeFor($secret)])
            ->assertOk()->assertJsonPath('access_token', 'token:user:3')->assertJsonPath('scope', 'orders:read')
            ->assertHeader('cache-control', 'no-store')->assertHeader('pragma', 'no-cache');
        $client->postJson('/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => $this->codeFor($secret)])
            ->assertUnauthorized();

        $second = $login->issueLoginToken('user:3');
        self::assertIsString($second['challenge_token']);
        $client->postJson('/auth/two-factor/challenge', ['challenge_token' => $second['challenge_token'], 'recovery_code' => $codes[0]])
            ->assertOk()->assertJsonPath('access_token', 'token:user:3')->assertHeader('cache-control', 'no-store');

        $third = $login->issueLoginToken('user:3');
        self::assertIsString($third['challenge_token']);
        foreach ([422, 422, 401] as $status) {
            $client->postJson('/auth/two-factor/challenge', ['challenge_token' => $third['challenge_token'], 'code' => '222222'])
                ->assertStatus($status);
        }
        $client->postJson('/auth/two-factor/challenge', ['challenge_token' => str_repeat('a', 64), 'code' => '222222'])
            ->assertUnauthorized();

        $this->now += 30;
        $manager->postJson('/auth/two-factor/recovery-codes', ['code' => $this->codeFor($secret)])->assertOk();
        $this->now += 30;
        $manager->postJson('/auth/two-factor/totp/disable', ['code' => '333333'])->assertUnprocessableEntity();
        $manager->postJson('/auth/two-factor/totp/disable', ['code' => $this->codeFor($secret)])->assertNoContent();
        self::assertSame(['access_token' => 'token:user:3', 'scope' => '*'], $login->issueLoginToken('user:3'));
        $manager->getJson('/auth/two-factor/passkeys')->assertNotFound();
    }

    public function testExpiredChallengesAreRejectedAndPruned(): void
    {
        $enrollment = $this->twoFactor->enable('user:4', 'x');
        $this->twoFactor->confirm('user:4', $this->code($enrollment));
        $login = new TwoFactorLogin(new FakeTokenIssuer(), $this->twoFactor);
        $challenge = $login->issueLoginToken('user:4');
        self::assertIsString($challenge['challenge_token']);
        $this->now += 301;
        try {
            $login->complete($challenge['challenge_token'], $this->code($enrollment));
            self::fail('An expired challenge must be rejected.');
        } catch (HttpException $expired) {
            self::assertSame(401, $expired->status);
        }
        self::assertSame(1, $this->store->pruneChallenges());
        $this->expectException(ValidationException::class);
        $login->complete($login->issueLoginToken('user:4')['challenge_token'] ?? '');
    }

    public function testPasskeysRegisterAuthenticateAndCompleteALogin(): void
    {
        $passkeys = new Passkeys($this->store, 'Acme', 'example.test', ['https://example.test']);
        $authenticator = new SoftwareAuthenticator('example.test', 'https://example.test');
        $login = new TwoFactorLogin(new FakeTokenIssuer(), $this->twoFactor, $passkeys);
        $app = new App(discoverPackages: false);
        (new AuthRoutes(throttleStore: new MemoryRateLimitStore(), throttleBurst: 1_000, extensions: [new TwoFactorRoutes($login)]))
            ->register($app, '/auth');
        $manager = (new TestClient($app))->actingAs(new TokenPrincipal('user:5', ['*'], 'jti'));

        $options = $manager->postJson('/auth/two-factor/passkeys/options')->assertOk();
        $creation = $options->json('options');
        self::assertIsArray($creation);
        self::assertSame('example.test', $creation['rp']['id'] ?? null);
        $token = $options->json('token');
        self::assertIsString($token);
        $created = $manager->postJson('/auth/two-factor/passkeys', [
            'token' => $token,
            'credential' => json_decode($authenticator->create($creation), true),
            'name' => 'Laptop',
        ])->assertStatus(201);
        $id = $created->json('id');
        self::assertIsString($id);
        $manager->postJson('/auth/two-factor/passkeys', ['token' => $token, 'credential' => $authenticator->create($creation)])
            ->assertUnprocessableEntity();
        $manager->getJson('/auth/two-factor/passkeys')->assertOk()->assertJsonPath('data.0.name', 'Laptop');

        $first = $login->issueLoginToken('user:5', ['profile']);
        self::assertSame(['passkey'], $first['methods']);
        self::assertIsString($first['challenge_token']);
        $client = new TestClient($app);
        $request = $client->postJson('/auth/two-factor/passkey/options', ['challenge_token' => $first['challenge_token']])
            ->assertOk()->assertHeader('cache-control', 'no-store')->assertHeader('pragma', 'no-cache');
        $requestOptions = $request->json('options');
        self::assertIsArray($requestOptions);
        $assertion = $authenticator->get($requestOptions);
        $client->postJson('/auth/two-factor/passkey', [
            'challenge_token' => $first['challenge_token'],
            'passkey_token' => $request->json('token'),
            'credential' => $assertion,
        ])->assertOk()->assertJsonPath('access_token', 'token:user:5')->assertJsonPath('scope', 'profile')
            ->assertHeader('cache-control', 'no-store')->assertHeader('pragma', 'no-cache');

        $replayed = $passkeys->authenticationOptions('user:5');
        self::assertNull($passkeys->authenticate($replayed['token'], $assertion), 'A signature over another challenge fails.');
        $again = $passkeys->authenticationOptions('user:5');
        self::assertSame('user:5', $passkeys->authenticate($again['token'], $authenticator->get($again['options'])));
        self::assertNull($passkeys->authenticate($again['token'], $authenticator->get($again['options'])), 'Options are single use.');
        $other = $passkeys->authenticationOptions('user:5');
        self::assertNull($passkeys->authenticate($other['token'], $authenticator->get($other['options']), 'user:6'));
        $phishing = new SoftwareAuthenticator('example.test', 'https://evil.test');
        $evil = $passkeys->authenticationOptions();
        self::assertNull($passkeys->authenticate($evil['token'], $phishing->get($evil['options'], $authenticator->credentialId)));

        // Removing the last passkey needs a current factor: a step-up with that passkey (#68).
        $manager->deleteJson('/auth/two-factor/passkeys/' . $id)->assertForbidden();
        $stepUp = $manager->postJson('/auth/two-factor/step-up/options', ['action' => TwoFactorRoutes::ACTION_PASSKEY_REMOVE])->assertOk();
        $stepUpOptions = $stepUp->json('options');
        self::assertIsArray($stepUpOptions);
        $stepUpToken = $manager->postJson('/auth/two-factor/step-up', [
            'action' => TwoFactorRoutes::ACTION_PASSKEY_REMOVE,
            'token' => $stepUp->json('token'),
            'credential' => $authenticator->get($stepUpOptions),
        ])->assertOk()->json('step_up_token');
        $manager->deleteJson('/auth/two-factor/passkeys/' . $id, ['step_up_token' => $stepUpToken])->assertNoContent();
        $manager->deleteJson('/auth/two-factor/passkeys/' . $id)->assertNotFound();
        self::assertFalse($passkeys->has('user:5'));
    }

    private function code(TotpEnrollment $enrollment, int $offset = 0): string
    {
        return $this->codeFor($enrollment->secret, $offset);
    }

    private function codeFor(string $secret, int $offset = 0): string
    {
        return TOTP::createFromSecret($secret, new \Nimbus\TwoFactor\UnixClock($this->store))->at($this->now + $offset);
    }
}

final class FakeTokenIssuer implements LoginTokenIssuer
{
    public function issueLoginToken(string $subject, array $abilities = ['*']): array
    {
        return ['access_token' => 'token:' . $subject, 'scope' => implode(' ', $abilities)];
    }
}
