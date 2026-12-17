<?php

declare(strict_types=1);

namespace Nimbus\Tests\TwoFactor;

use Nimbus\Security\Crypt;
use Nimbus\TwoFactor\Passkeys;
use Nimbus\TwoFactor\TwoFactor;
use Nimbus\TwoFactor\TwoFactorLogin;
use Nimbus\TwoFactor\TwoFactorStore;
use Nimbus\TwoFactor\WebauthnCredentialKindMigration;
use Nimbus\Validation\ValidationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Passkeys and Android restore keys share `webauthn_credentials` but never stand in for each
 * other (#531): a restore key (no user verification, in the cloud backup) is not a second
 * factor, and a second-factor passkey does not sign in on the restore endpoint.
 */
#[CoversClass(Passkeys::class)]
#[CoversClass(TwoFactorLogin::class)]
#[CoversClass(WebauthnCredentialKindMigration::class)]
final class TwoFactorCredentialKindTest extends TestCase
{
    private const string APP_ORIGIN = 'android:apk-key-hash:47DEQpj8HBSa-_TImW-5JCeuQeRkm5NMpJWZG3hSuFU';

    private ?TwoFactorTestDatabase $database = null;

    private TwoFactorStore $store;

    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    public function testRestoreKeysAndPasskeysNeverAuthenticateForEachOther(): void
    {
        $this->open(TwoFactorTestDatabase::create());
        // The risky configuration of the card: the sign-in passkeys also accept the app origin.
        $passkeys = new Passkeys($this->store, 'Acme', 'example.test', ['https://example.test', self::APP_ORIGIN]);
        $restoreKeys = Passkeys::forRestoreKeys($this->store, 'Acme', 'example.test', [self::APP_ORIGIN]);
        self::assertSame(Passkeys::KIND_PASSKEY, $passkeys->kind());
        self::assertSame(Passkeys::KIND_RESTORE, $restoreKeys->kind());

        $passkey = new SoftwareAuthenticator('example.test', self::APP_ORIGIN);
        $creation = $passkeys->registrationOptions('user:5', 'ana');
        $passkeys->register('user:5', $creation['token'], $passkey->create($creation['options']), 'Phone');
        $restoreKey = new SoftwareAuthenticator('example.test', self::APP_ORIGIN);
        $creation = $restoreKeys->registrationOptions('user:7', 'bia');
        self::assertSame('discouraged', $creation['options']['authenticatorSelection']['userVerification'] ?? null);
        $restoreKeys->register('user:7', $creation['token'], $restoreKey->create($creation['options']), 'Restore key');

        // Each kind signs in with its own instance.
        $options = $passkeys->authenticationOptions();
        self::assertSame('user:5', $passkeys->authenticate($options['token'], $passkey->get($options['options'])));
        $options = $restoreKeys->authenticationOptions();
        self::assertSame('user:7', $restoreKeys->authenticate($options['token'], $restoreKey->get($options['options'])));

        // A restore key is not a passkey, with or without an expected subject.
        $options = $passkeys->authenticationOptions();
        self::assertNull($passkeys->authenticate($options['token'], $restoreKey->get($options['options'])));
        $options = $passkeys->authenticationOptions();
        self::assertNull($passkeys->authenticate($options['token'], $restoreKey->get($options['options']), 'user:7'));
        // A second-factor passkey does not sign in on the restore endpoint.
        $options = $restoreKeys->authenticationOptions();
        self::assertNull($restoreKeys->authenticate($options['token'], $passkey->get($options['options'])));
        // Nor does a ceremony of one kind finish with the other.
        $options = $restoreKeys->authenticationOptions();
        self::assertNull($passkeys->authenticate($options['token'], $passkey->get($options['options'])));
        $options = $passkeys->authenticationOptions();
        self::assertNull($restoreKeys->authenticate($options['token'], $restoreKey->get($options['options'])));

        self::assertTrue($passkeys->has('user:5'));
        self::assertFalse($passkeys->has('user:7'));
        self::assertTrue($restoreKeys->has('user:7'));
        self::assertFalse($restoreKeys->has('user:5'));
        self::assertSame([], $passkeys->list('user:7'));
        $listed = $restoreKeys->list('user:7');
        self::assertCount(1, $listed);
        self::assertFalse($passkeys->delete('user:7', $listed[0]->id), 'The passkeys instance cannot delete a restore key.');
        $allowed = $restoreKeys->authenticationOptions('user:7')['options']['allowCredentials'] ?? null;
        self::assertIsArray($allowed);
        self::assertCount(1, $allowed);
        self::assertSame([], $passkeys->authenticationOptions('user:7')['options']['allowCredentials'] ?? []);
        self::assertTrue($restoreKeys->delete('user:7', $listed[0]->id));
        self::assertFalse($restoreKeys->has('user:7'));
    }

    public function testARestoreKeyIsNotASecondFactor(): void
    {
        $this->open(TwoFactorTestDatabase::create());
        $passkeys = new Passkeys($this->store, 'Acme', 'example.test', ['https://example.test', self::APP_ORIGIN]);
        $restoreKeys = Passkeys::forRestoreKeys($this->store, 'Acme', 'example.test', [self::APP_ORIGIN]);
        $twoFactor = new TwoFactor($this->store, new Crypt(random_bytes(32)), 'Acme');
        $login = new TwoFactorLogin(new FakeTokenIssuer(), $twoFactor, $passkeys);

        $restoreKey = new SoftwareAuthenticator('example.test', self::APP_ORIGIN);
        $creation = $restoreKeys->registrationOptions('user:7', 'bia');
        $restoreKeys->register('user:7', $creation['token'], $restoreKey->create($creation['options']));
        $passkey = new SoftwareAuthenticator('example.test', self::APP_ORIGIN);
        $creation = $passkeys->registrationOptions('user:7', 'bia');
        $passkeys->register('user:7', $creation['token'], $passkey->create($creation['options']));

        $challenge = $login->issueLoginToken('user:7', ['profile']);
        self::assertSame(['passkey'], $challenge['methods'] ?? null);
        self::assertIsString($challenge['challenge_token'] ?? null);
        $request = $login->passkeyOptions($challenge['challenge_token']);
        try {
            $login->completeWithPasskey($challenge['challenge_token'], $request['token'], $restoreKey->get($request['options']));
            self::fail('A restore key completed a two-factor login.');
        } catch (ValidationException) {
        }
        $request = $login->passkeyOptions($challenge['challenge_token']);
        $completed = $login->completeWithPasskey($challenge['challenge_token'], $request['token'], $passkey->get($request['options']));
        self::assertSame('token:user:7', $completed['access_token'] ?? null);

        // Only restore keys: no passkey method, the login is not a two-factor one.
        self::assertTrue($passkeys->delete('user:7', $passkeys->list('user:7')[0]->id));
        self::assertArrayNotHasKey('methods', $login->issueLoginToken('user:7', ['profile']));

        $this->expectException(\InvalidArgumentException::class);
        new TwoFactorLogin(new FakeTokenIssuer(), $twoFactor, $restoreKeys);
    }

    public function testRestoreKeysTakeOnlyAndroidAppOrigins(): void
    {
        $this->open(TwoFactorTestDatabase::create());
        foreach ([['https://example.test'], [self::APP_ORIGIN, 'https://example.test'], ['android:apk-key-hash:'], ['ios:bundle-id:com.example']] as $origins) {
            try {
                Passkeys::forRestoreKeys($this->store, 'Acme', 'example.test', $origins);
                self::fail('Accepted restore key origins ' . implode(', ', $origins));
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('Android app origins', $error->getMessage());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        new Passkeys($this->store, 'Acme', 'example.test', ['https://example.test'], kind: 'backup');
    }

    /** The constructor holds the restore-key invariants, not only the factory (#537). */
    public function testTheConstructorHoldsTheRestoreKeyInvariants(): void
    {
        $this->open(TwoFactorTestDatabase::create());
        foreach ([['https://example.test'], [self::APP_ORIGIN, 'https://example.test'], ['android:apk-key-hash:']] as $origins) {
            try {
                new Passkeys($this->store, 'Acme', 'example.test', $origins, kind: Passkeys::KIND_RESTORE);
                self::fail('The constructor accepted restore key origins ' . implode(', ', $origins));
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('Android app origins', $error->getMessage());
            }
        }
        $restoreKeys = new Passkeys($this->store, 'Acme', 'example.test', [self::APP_ORIGIN],
            userVerification: 'required', kind: Passkeys::KIND_RESTORE);
        $options = $restoreKeys->registrationOptions('user:7', 'bia')['options'];
        self::assertSame('discouraged', $options['authenticatorSelection']['userVerification'] ?? null);
        self::assertSame('discouraged', $restoreKeys->authenticationOptions()['options']['userVerification'] ?? null);
        // Passkeys keep the verification they ask for.
        $passkeys = new Passkeys($this->store, 'Acme', 'example.test', ['https://example.test'], userVerification: 'required');
        self::assertSame('required', $passkeys->authenticationOptions()['options']['userVerification'] ?? null);
    }

    public function testDeleteAllRemovesOnlyTheSubjectsCredentialsOfItsKind(): void
    {
        $this->open(TwoFactorTestDatabase::create());
        $passkeys = new Passkeys($this->store, 'Acme', 'example.test', ['https://example.test', self::APP_ORIGIN]);
        $restoreKeys = Passkeys::forRestoreKeys($this->store, 'Acme', 'example.test', [self::APP_ORIGIN]);
        foreach ([[$passkeys, 'user:7'], [$restoreKeys, 'user:7'], [$restoreKeys, 'user:7'], [$restoreKeys, 'user:8']] as [$instance, $subject]) {
            $creation = $instance->registrationOptions($subject, 'name');
            $instance->register($subject, $creation['token'], (new SoftwareAuthenticator('example.test', self::APP_ORIGIN))->create($creation['options']));
        }

        self::assertSame(2, $restoreKeys->deleteAll('user:7'));
        self::assertFalse($restoreKeys->has('user:7'));
        self::assertTrue($passkeys->has('user:7'), 'The passkey stays.');
        self::assertTrue($restoreKeys->has('user:8'), 'Another subject keeps its keys.');
        self::assertSame(0, $restoreKeys->deleteAll('user:7'));
        self::assertSame(1, $passkeys->deleteAll('user:7'));
        self::assertSame(0, $passkeys->deleteAll(''));

        $creation = $passkeys->registrationOptions('user:8', 'name');
        $passkeys->register('user:8', $creation['token'], (new SoftwareAuthenticator('example.test', self::APP_ORIGIN))->create($creation['options']));
        self::assertSame(2, $this->store->deleteWebauthnCredentials('user:8'), 'Every kind without one.');
        self::assertSame([], $this->store->db()->select()->from('webauthn_credentials')->fetchAll());
    }

    public function testExistingCredentialsBecomePasskeysAndKeepSigningIn(): void
    {
        // A credential registered on the 0.8 schema (no kind column).
        $this->open(TwoFactorTestDatabase::create(credentialKind: false));
        $authenticator = new SoftwareAuthenticator('example.test', 'https://example.test');
        $row = $this->rowRegisteredElsewhere($authenticator);
        unset($row['kind']);
        $this->store->db()->insert('webauthn_credentials')->values($row)->run();
        self::assertArrayNotHasKey('kind', $this->store->db()->select()->from('webauthn_credentials')->fetchAll()[0] ?? []);

        $this->database?->migrateCredentialKind();
        $stored = $this->store->db()->select()->from('webauthn_credentials')->fetchAll();
        self::assertCount(1, $stored);
        self::assertSame(Passkeys::KIND_PASSKEY, $stored[0]['kind'] ?? null);

        $passkeys = new Passkeys($this->store, 'Acme', 'example.test', ['https://example.test']);
        $options = $passkeys->authenticationOptions('user:5');
        self::assertSame('user:5', $passkeys->authenticate($options['token'], $authenticator->get($options['options'])));
        $restoreKeys = Passkeys::forRestoreKeys($this->store, 'Acme', 'example.test', [self::APP_ORIGIN]);
        self::assertFalse($restoreKeys->has('user:5'));
    }

    /** A rollback cannot turn a restore key into a passkey for a later migrate (#531, QA). */
    public function testRollingBackTheKindMigrationDeletesRestoreKeys(): void
    {
        // Without the 0.8.8 migration, so the kind migration is the last one to roll back.
        $this->open(TwoFactorTestDatabase::create(lockCount: false));
        $passkeys = new Passkeys($this->store, 'Acme', 'example.test', ['https://example.test', self::APP_ORIGIN]);
        $restoreKeys = Passkeys::forRestoreKeys($this->store, 'Acme', 'example.test', [self::APP_ORIGIN]);
        $passkey = new SoftwareAuthenticator('example.test', self::APP_ORIGIN);
        $creation = $passkeys->registrationOptions('user:5', 'ana');
        $passkeys->register('user:5', $creation['token'], $passkey->create($creation['options']));
        $restoreKey = new SoftwareAuthenticator('example.test', self::APP_ORIGIN);
        $creation = $restoreKeys->registrationOptions('user:7', 'bia');
        $restoreKeys->register('user:7', $creation['token'], $restoreKey->create($creation['options']));

        $this->database?->rollbackCredentialKind();
        $rows = $this->store->db()->select()->from('webauthn_credentials')->fetchAll();
        self::assertCount(1, $rows, 'Only the passkey stays on the 0.8 schema.');
        self::assertSame('user:5', $rows[0]['subject'] ?? null);
        self::assertArrayNotHasKey('kind', $rows[0]);

        $this->database?->migrateCredentialKind();
        $options = $passkeys->authenticationOptions('user:7');
        self::assertNull($passkeys->authenticate($options['token'], $restoreKey->get($options['options'])));
        $options = $passkeys->authenticationOptions();
        self::assertNull($passkeys->authenticate($options['token'], $restoreKey->get($options['options'])));
        $options = $passkeys->authenticationOptions('user:5');
        self::assertSame('user:5', $passkeys->authenticate($options['token'], $passkey->get($options['options'])));
    }

    /** A patch release must not need the migration for what worked before it (0.8.4 schema). */
    public function testPasskeysKeepWorkingWithoutTheKindColumn(): void
    {
        $this->open(TwoFactorTestDatabase::create(credentialKind: false));
        self::assertFalse($this->store->hasCredentialKind());
        $passkeys = new Passkeys($this->store, 'Acme', 'example.test', ['https://example.test']);
        $passkey = new SoftwareAuthenticator('example.test', 'https://example.test');
        $creation = $passkeys->registrationOptions('user:5', 'ana');
        $registered = $passkeys->register('user:5', $creation['token'], $passkey->create($creation['options']), 'Laptop');
        $rows = $this->store->db()->select()->from('webauthn_credentials')->fetchAll();
        self::assertCount(1, $rows);
        self::assertArrayNotHasKey('kind', $rows[0]);

        $options = $passkeys->authenticationOptions();
        self::assertSame('user:5', $passkeys->authenticate($options['token'], $passkey->get($options['options'])));
        $options = $passkeys->authenticationOptions('user:5');
        self::assertCount(1, $options['options']['allowCredentials'] ?? []);
        self::assertSame('user:5', $passkeys->authenticate($options['token'], $passkey->get($options['options']), 'user:5'));
        self::assertTrue($passkeys->has('user:5'));
        self::assertSame($registered->id, $passkeys->list('user:5')[0]->id ?? null);
        $creation = $passkeys->registrationOptions('user:5', 'ana');
        self::assertCount(1, $creation['options']['excludeCredentials'] ?? [], 'The registered passkey is excluded.');

        // The second factor of a 0.8.4 application.
        $twoFactor = new TwoFactor($this->store, new Crypt(random_bytes(32)), 'Acme');
        $login = new TwoFactorLogin(new FakeTokenIssuer(), $twoFactor, $passkeys);
        $challenge = $login->issueLoginToken('user:5', ['profile']);
        self::assertSame(['passkey'], $challenge['methods'] ?? null);
        self::assertIsString($challenge['challenge_token'] ?? null);
        $request = $login->passkeyOptions($challenge['challenge_token']);
        $completed = $login->completeWithPasskey($challenge['challenge_token'], $request['token'], $passkey->get($request['options']));
        self::assertSame('token:user:5', $completed['access_token'] ?? null);

        self::assertTrue($passkeys->delete('user:5', $registered->id));
        $creation = $passkeys->registrationOptions('user:5', 'ana');
        $passkeys->register('user:5', $creation['token'], (new SoftwareAuthenticator('example.test', 'https://example.test'))->create($creation['options']));
        self::assertSame(0, $this->store->deleteWebauthnCredentials('user:5', Passkeys::KIND_RESTORE));
        self::assertSame(1, $passkeys->deleteAll('user:5'));
        self::assertSame([], $this->store->db()->select()->from('webauthn_credentials')->fetchAll());
    }

    /** Without the column a restore key would be stored as, and pass for, a passkey. */
    public function testRestoreKeysRefuseTheSchemaWithoutTheKindColumn(): void
    {
        $this->open(TwoFactorTestDatabase::create(credentialKind: false));
        $restoreKeys = Passkeys::forRestoreKeys($this->store, 'Acme', 'example.test', [self::APP_ORIGIN]);
        $byConstructor = new Passkeys($this->store, 'Acme', 'example.test', [self::APP_ORIGIN], kind: Passkeys::KIND_RESTORE);
        // A pending restore-key registration (as one started before a rollback would be): never consumed.
        $token = $this->store->createChallenge('restore-register', 'user:7', ['options' => '{}'], 300);
        $ceremonies = [
            'registrationOptions' => static fn (Passkeys $keys): mixed => $keys->registrationOptions('user:7', 'bia'),
            'register' => static fn (Passkeys $keys): mixed => $keys->register('user:7', $token, '{}'),
            'authenticationOptions' => static fn (Passkeys $keys): mixed => $keys->authenticationOptions(),
            'authenticate' => static fn (Passkeys $keys): mixed => $keys->authenticate(str_repeat('a', 64), '{}'),
        ];
        foreach ([$restoreKeys, $byConstructor] as $keys) {
            foreach ($ceremonies as $name => $ceremony) {
                try {
                    $ceremony($keys);
                    self::fail($name . ' ran for restore keys without the kind column.');
                } catch (\LogicException $error) {
                    self::assertSame('Restore keys need the add_webauthn_credential_kind migration (WebauthnCredentialKindMigration).', $error->getMessage());
                }
            }
            self::assertFalse($keys->has('user:7'));
            self::assertSame([], $keys->list('user:7'));
            self::assertFalse($keys->delete('user:7', 'any'));
            self::assertSame(0, $keys->deleteAll('user:7'));
        }
        self::assertSame([], $this->store->db()->select()->from('webauthn_credentials')->fetchAll(), 'No restore key is written.');
        self::assertCount(1, $this->store->db()->select()->from('two_factor_challenges')->fetchAll(), 'Only the pending registration, not consumed; no ceremony started.');
    }

    /** The migration run later: old passkeys stay passkeys, and a running store sees the column. */
    public function testMigratingLaterKeepsThePasskeysAndEnablesRestoreKeys(): void
    {
        $this->open(TwoFactorTestDatabase::create(credentialKind: false));
        $passkeys = new Passkeys($this->store, 'Acme', 'example.test', ['https://example.test', self::APP_ORIGIN]);
        $restoreKeys = Passkeys::forRestoreKeys($this->store, 'Acme', 'example.test', [self::APP_ORIGIN]);
        $passkey = new SoftwareAuthenticator('example.test', self::APP_ORIGIN);
        $creation = $passkeys->registrationOptions('user:5', 'ana');
        $passkeys->register('user:5', $creation['token'], $passkey->create($creation['options']));
        self::assertFalse($this->store->hasCredentialKind());

        $this->database?->migrateCredentialKind();
        self::assertTrue($this->store->hasCredentialKind(), 'The same store sees the column once it is there.');
        self::assertSame(Passkeys::KIND_PASSKEY, $this->store->db()->select()->from('webauthn_credentials')->fetchAll()[0]['kind'] ?? null);
        $options = $passkeys->authenticationOptions('user:5');
        self::assertSame('user:5', $passkeys->authenticate($options['token'], $passkey->get($options['options'])));
        $options = $restoreKeys->authenticationOptions();
        self::assertNull($restoreKeys->authenticate($options['token'], $passkey->get($options['options'])), 'The old passkey is not a restore key.');

        $restoreKey = new SoftwareAuthenticator('example.test', self::APP_ORIGIN);
        $creation = $restoreKeys->registrationOptions('user:5', 'ana');
        $restoreKeys->register('user:5', $creation['token'], $restoreKey->create($creation['options']));
        $options = $restoreKeys->authenticationOptions();
        self::assertSame('user:5', $restoreKeys->authenticate($options['token'], $restoreKey->get($options['options'])));
        $options = $passkeys->authenticationOptions();
        self::assertNull($passkeys->authenticate($options['token'], $restoreKey->get($options['options'])));
    }

    private function open(TwoFactorTestDatabase $database): void
    {
        $this->database = $database;
        $this->store = new TwoFactorStore($database->databases, clock: static fn (): int => 1_800_000_000);
    }

    /**
     * The stored row of a passkey registered by `$authenticator` on a separate database.
     *
     * @return array<string, mixed>
     */
    private function rowRegisteredElsewhere(SoftwareAuthenticator $authenticator): array
    {
        $other = TwoFactorTestDatabase::create();
        try {
            $store = new TwoFactorStore($other->databases, clock: static fn (): int => 1_800_000_000);
            $passkeys = new Passkeys($store, 'Acme', 'example.test', ['https://example.test']);
            $creation = $passkeys->registrationOptions('user:5', 'ana');
            $passkeys->register('user:5', $creation['token'], $authenticator->create($creation['options']));
            $row = $store->db()->select()->from('webauthn_credentials')->fetchAll()[0] ?? null;
            self::assertIsArray($row);
            $keyed = [];
            foreach ($row as $column => $value) {
                $keyed[(string) $column] = $value;
            }
            return $keyed;
        } finally {
            $other->drop();
        }
    }
}
