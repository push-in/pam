<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin;

use Nimbus\Admin\Admin;
use Nimbus\Admin\AdminController;
use Nimbus\Admin\AdminField;
use Nimbus\Admin\AdminResource;
use Nimbus\Admin\EntityMetadata;
use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\Principal;
use Nimbus\Auth\SessionAuthenticator;
use Nimbus\Database\ArcanoSchemaCompiler;
use Nimbus\Database\ArcanoServiceProvider;
use Nimbus\Database\DatabaseConfig;
use Nimbus\Database\EntityFields;
use Nimbus\Session\MemorySessionStore;
use Nimbus\Session\SessionServiceProvider;
use Nimbus\Testing\TestCase;
use Nimbus\Testing\TestClient;
use Arcano\ORM\Select;
use Nimbus\Tests\Fixtures\Credentials\Account;
use Pam\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;

/**
 * The credentials of an entity never reach the panel: camelCase properties, renamed columns
 * and `text` or `json` columns included, and whatever a resource's `fields()` asks.
 */
#[CoversClass(EntityMetadata::class)]
#[CoversClass(AdminController::class)]
final class AdminSecretFieldsTest extends TestCase
{
    /** Credential fields of the Account fixture and the marker stored in each. */
    private const array SECRETS = [
        'passwordHash' => 'HASH-VALUE',
        'rememberToken' => 'REMEMBER-VALUE',
        'apiToken' => 'APITOKEN-VALUE',
        'twoFactorSecret' => 'TOTPSECRET-VALUE',
        'twoFactorRecoveryCodes' => 'RECOVERY-VALUE',
        'secret' => 'SECRET-VALUE',
        'authenticator' => 'AUTHENTICATOR-VALUE',
        'backupCodes' => 'BACKUP-VALUE',
    ];

    /** `password*` fields hidden by default, with the widget of their column. */
    private const array PASSWORD_PREFIXED = [
        'passwordHistory' => 'textarea',
        'passwordReuse' => 'json',
        'passwordStrength' => 'select',
        'passwordHint' => 'password',
    ];

    /** String fields with a secret name (EntityFields::isSecretName(), the audit log's rule) and their markers. */
    private const array SECRET_NAMED = [
        'accessToken' => 'ACCESSTOKEN-MARK',
        'clientSecret' => 'CLIENTSECRET-MARK',
        'webhookSecret' => 'WEBHOOKSECRET-MARK',
        'apiKey' => 'APIKEY-MARK',
        'smtpPassword' => 'SMTPPASSWORD-MARK',
    ];

    private string $path = '';

    protected function setUp(): void
    {
        if (!class_exists(\Arcano\ORM\ORM::class)) {
            self::markTestSkipped('pushinbr/arcano is not installed.');
        }
        $this->path = (string) tempnam(sys_get_temp_dir(), 'nimbus-admin-secrets');
        parent::setUp();
        $this->arcano()->database()->execute('CREATE TABLE accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, '
            . 'email TEXT NOT NULL, password_hash TEXT NOT NULL, remember_token TEXT, api_token TEXT, '
            . 'two_factor_secret TEXT, two_factor_recovery_codes TEXT, secret TEXT, totp_secret TEXT, '
            . 'recovery_codes TEXT, bio TEXT, settings TEXT, preferences TEXT, password_changed_at TEXT, password_history TEXT, '
            . 'password_reuse TEXT, password_strength TEXT, password_hint TEXT, password_version INTEGER, '
            . 'access_token TEXT, client_secret TEXT, webhook_secret TEXT, api_key TEXT, smtp_password TEXT, '
            . 'token_expires_at TEXT, token_count INTEGER)');
        $account = new Account();
        $account->email = 'ada@example.test';
        $account->passwordHash = self::SECRETS['passwordHash'];
        $account->rememberToken = self::SECRETS['rememberToken'];
        $account->apiToken = self::SECRETS['apiToken'];
        $account->twoFactorSecret = self::SECRETS['twoFactorSecret'];
        $account->twoFactorRecoveryCodes = self::SECRETS['twoFactorRecoveryCodes'];
        $account->secret = self::SECRETS['secret'];
        $account->authenticator = self::SECRETS['authenticator'];
        $account->backupCodes = [self::SECRETS['backupCodes']];
        $account->bio = 'Mathematician';
        $account->settings = ['theme' => 'dark'];
        $account->passwordHistory = 'PWHISTORY-VALUE';
        $account->passwordReuse = ['PWREUSE-VALUE'];
        $account->passwordStrength = 'strong';
        $account->passwordHint = 'PWHINT-VALUE';
        $account->passwordVersion = 7;
        foreach (self::SECRET_NAMED as $name => $marker) {
            $account->{$name} = $marker;
        }
        $account->tokenExpiresAt = new \DateTimeImmutable('2027-01-02 03:04:05');
        $account->tokenCount = 31;
        $this->arcano()->entityManager()->persist($account)->run();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        @unlink($this->path);
    }

    public function testCredentialFieldsAreHiddenWhateverTheirTypeOrSpelling(): void
    {
        $fields = EntityMetadata::of($this->arcano()->orm()->getSchema(), Account::class)->fields;

        foreach (array_keys(self::SECRETS) as $name) {
            self::assertSame('password', $fields[$name]->type, $name);
            self::assertFalse($fields[$name]->onList, $name);
            self::assertFalse($fields[$name]->onForm, $name);
            self::assertFalse($fields[$name]->searchable, $name);
            self::assertFalse($fields[$name]->filterable, $name);
        }
        // Ordinary fields of the same types keep their widgets.
        self::assertSame('email', $fields['email']->type);
        self::assertSame('textarea', $fields['bio']->type);
        self::assertSame('json', $fields['settings']->type);
        self::assertSame('datetime', $fields['passwordChangedAt']->type);
    }

    public function testListAndFormNeverShowCredentials(): void
    {
        $this->actingAs(new CredentialsAdmin());
        $this->client()->getJson('/admin/api/resources/accounts/1')->assertOk()->assertJsonPath('data.values.email', 'ada@example.test');
        $this->assertNeverSent('accounts', array_keys(self::SECRETS), self::SECRETS);
    }

    public function testPasswordPrefixedFieldsAreHiddenByDefaultUnlessTheyHoldANumberOrADate(): void
    {
        $fields = EntityMetadata::of($this->arcano()->orm()->getSchema(), Account::class)->fields;
        foreach (self::PASSWORD_PREFIXED as $name => $type) {
            self::assertSame($type, $fields[$name]->type, $name);
            self::assertFalse($fields[$name]->onList, $name);
            self::assertFalse($fields[$name]->onForm, $name);
            self::assertFalse($fields[$name]->searchable, $name);
        }
        self::assertSame('number', $fields['passwordVersion']->type);
        self::assertSame('datetime', $fields['passwordChangedAt']->type);

        $this->actingAs(new CredentialsAdmin());
        self::assertContains('passwordVersion', $this->formFields('accounts'));
        $this->assertNeverSent('accounts', array_keys(self::PASSWORD_PREFIXED), ['PWHISTORY-VALUE', 'PWREUSE-VALUE', 'PWHINT-VALUE']);

        // The default resource does not write them either.
        [$browser, $headers] = $this->browser();
        $browser->putJson('/admin/api/resources/accounts/1', ['email' => 'grace@example.test',
            'passwordHistory' => 'ATTACKER', 'passwordReuse' => ['ATTACKER'], 'passwordStrength' => 'weak', 'passwordHint' => 'ATTACKER'], $headers)
            ->assertOk();
        $row = $this->row();
        self::assertSame('grace@example.test', $row['email'] ?? null);
        self::assertSame('PWHISTORY-VALUE', $row['password_history'] ?? null);
        self::assertSame('["PWREUSE-VALUE"]', $row['password_reuse'] ?? null);
        self::assertSame('strong', $row['password_strength'] ?? null);
        self::assertSame('PWHINT-VALUE', $row['password_hint'] ?? null);
    }

    /**
     * Any field whose name holds a credential is hidden by the rule of the audit log
     * (`EntityFields::isSecretName()`): `accessToken`, `client_secret`, `api_key` and the
     * others are `password` fields, off the list and the form, while a date or a number with
     * such a name (`tokenExpiresAt`, `tokenCount`) is shown (#524).
     */
    public function testSecretNamedFieldsAreHiddenUnlessTheyHoldANumberOrADate(): void
    {
        $fields = EntityMetadata::of($this->arcano()->orm()->getSchema(), Account::class)->fields;
        foreach (array_keys(self::SECRET_NAMED) as $name) {
            self::assertSame('password', $fields[$name]->type, $name);
            self::assertFalse($fields[$name]->onList, $name);
            self::assertFalse($fields[$name]->onForm, $name);
            self::assertFalse($fields[$name]->searchable, $name);
            self::assertFalse($fields[$name]->filterable, $name);
        }
        self::assertSame('datetime', $fields['tokenExpiresAt']->type);
        self::assertTrue($fields['tokenExpiresAt']->onForm);
        self::assertSame('number', $fields['tokenCount']->type);
        self::assertTrue($fields['tokenCount']->onList);

        $this->actingAs(new CredentialsAdmin());
        $this->client()->getJson('/admin/api/resources/accounts')->assertOk()->assertJsonPath('data.0.display.tokenCount', '31');
        self::assertContains('tokenCount', $this->formFields('accounts'));
        self::assertContains('tokenExpiresAt', $this->formFields('accounts'));
        $this->assertNeverSent('accounts', array_keys(self::SECRET_NAMED), self::SECRET_NAMED);
        // The default resource does not write them either.
        [$browser, $headers] = $this->browser();
        $browser->putJson('/admin/api/resources/accounts/1', ['email' => 'grace@example.test',
            'tokenCount' => 32, ...array_map(static fn (): string => 'ATTACKER', self::SECRET_NAMED)], $headers)
            ->assertOk();
        $row = $this->row();
        self::assertSame(32, $row['token_count'] ?? null);
        foreach (self::SECRET_NAMED as $name => $marker) {
            self::assertSame($marker, $row[EntityFields::column($name)] ?? null, $name);
        }
    }

    /**
     * Every name the audit log masks is one the panel hides: both read
     * `EntityFields::isSecretName()` (#524).
     */
    public function testThePanelHidesEveryNameTheAuditLogMasks(): void
    {
        $field = new \ReflectionMethod(EntityMetadata::class, 'field');
        $plain = new \ReflectionProperty(SecretNameProbe::class, 'value');
        foreach (EntityFields::SECRET_NAME_PARTS as $part) {
            foreach (['my_' . $part . '_value', strtoupper($part)] as $column) {
                $admin = $field->invoke(null, $plain, $column, false, null);
                self::assertInstanceOf(AdminField::class, $admin);
                self::assertSame('password', $admin->type, $column);
                self::assertFalse($admin->onList || $admin->onForm, $column);
            }
        }
        $admin = $field->invoke(null, $plain, 'value', false, null);
        self::assertInstanceOf(AdminField::class, $admin);
        self::assertSame('text', $admin->type);
        self::assertTrue($admin->onForm);
    }

    /**
     * #1180: names of one-time codes and PINs are hidden like the audit log masks them, and a
     * number column named as a code (`otp_code`, `pin`, `verification_code`) is hidden too,
     * with its number widget. Counters and names that only contain the letters stay shown.
     */
    #[RequiresMethod(EntityFields::class, 'isSecretCodeName')]
    public function testCodeAndPinNamesAreHiddenEvenAsNumbers(): void
    {
        $field = new \ReflectionMethod(EntityMetadata::class, 'field');
        $text = new \ReflectionProperty(SecretNameProbe::class, 'value');
        $number = new \ReflectionProperty(SecretNameProbe::class, 'number');
        foreach (['passcode', 'pin_hash', 'pin_code', 'otp', 'otp_hash', 'sms_otp', 'verification_code', 'reset_code',
            'two_factor_code', 'priv_key', 'mnemonic', 'seed_phrase', 'wallet_pin'] as $column) {
            $admin = $field->invoke(null, $text, $column, false, null);
            self::assertInstanceOf(AdminField::class, $admin);
            self::assertSame('password', $admin->type, $column);
            self::assertFalse($admin->onList || $admin->onForm, $column);
        }
        foreach (['otp', 'otp_code', 'sms_code', 'pin', 'wallet_pin', 'verification_code'] as $column) {
            $admin = $field->invoke(null, $number, $column, false, 'int');
            self::assertInstanceOf(AdminField::class, $admin);
            self::assertSame('number', $admin->type, $column);
            self::assertFalse($admin->onList || $admin->onForm || $admin->searchable || $admin->filterable, $column);
        }
        foreach (['otp_attempts', 'pin_count'] as $column) {
            $admin = $field->invoke(null, $number, $column, false, 'int');
            self::assertInstanceOf(AdminField::class, $admin);
            self::assertTrue($admin->onList && $admin->onForm, $column);
        }
        foreach (['pin_color', 'shipping', 'opinion', 'footprint', 'screenshot_path', 'barcode'] as $column) {
            $admin = $field->invoke(null, $text, $column, false, null);
            self::assertInstanceOf(AdminField::class, $admin);
            self::assertSame('text', $admin->type, $column);
            self::assertTrue($admin->onForm, $column);
        }
    }

    /**
     * A resource that shows the `password*` fields again gets their values in the API, and
     * saving the values as the client got them, with only the e-mail changed, changes no other
     * column. A `password` field is never sent: left out or blank, it keeps the value.
     */
    public function testAResourceThatShowsPasswordPrefixedFieldsAgainKeepsTheirValuesOnSave(): void
    {
        $this->actingAs(new CredentialsAdmin());
        [$browser, $headers] = $this->browser();
        $values = $this->values($browser, 'reshown-accounts');
        self::assertSame('PWHISTORY-VALUE', $values['passwordHistory'] ?? null);
        self::assertSame(['PWREUSE-VALUE'], $values['passwordReuse'] ?? null);
        self::assertSame('strong', $values['passwordStrength'] ?? null);
        self::assertArrayNotHasKey('passwordHint', $values, 'A password is never sent.');
        self::assertArrayNotHasKey('accessToken', $values, 'A secret-named string is a password field too.');
        self::assertContains('passwordHint', $this->formFields('reshown-accounts'));
        // Listed again too, a password field shows no value in the list either.
        $list = $browser->getJson('/admin/api/resources/reshown-accounts')->assertOk()
            ->assertJsonPath('data.0.display.passwordHistory', 'PWHISTORY-VALUE');
        self::assertArrayNotHasKey('passwordHint', (array) $list->json('data.0.display'));
        self::assertArrayNotHasKey('accessToken', (array) $list->json('data.0.display'));
        self::assertStringNotContainsString('PWHINT-VALUE', $list->body());
        self::assertStringNotContainsString(self::SECRET_NAMED['accessToken'], $list->body());
        $before = $this->row();

        $values['email'] = 'grace@example.test';
        $browser->putJson('/admin/api/resources/reshown-accounts/1', $values, $headers)->assertOk();
        self::assertSame(array_replace($before, ['email' => 'grace@example.test']), $this->row());
        $browser->putJson('/admin/api/resources/reshown-accounts/1', [...$values, 'passwordHint' => '  '], $headers)->assertOk();
        self::assertSame(array_replace($before, ['email' => 'grace@example.test']), $this->row(), 'A blank password keeps the value.');

        // A value sent for the password field is written.
        $browser->putJson('/admin/api/resources/reshown-accounts/1', [...$values, 'passwordHint' => 'NEW-HINT'], $headers)->assertOk();
        self::assertSame('NEW-HINT', $this->row()['password_hint'] ?? null);
    }

    /**
     * JSON sent for a `json` field is saved, as text or decoded, and JSON the property cannot
     * hold (text for an `array` property) or text that is not JSON is a validation error,
     * never a 500.
     */
    public function testJsonThatThePropertyCannotHoldIsAValidationError(): void
    {
        $this->actingAs(new CredentialsAdmin());
        [$browser, $headers] = $this->browser();
        $values = $this->values($browser, 'reshown-accounts');
        $url = '/admin/api/resources/reshown-accounts/1';

        $browser->putJson($url, [...$values, 'passwordReuse' => '["x", "y"]'], $headers)->assertOk();
        self::assertSame('["x","y"]', $this->row()['password_reuse'] ?? null);
        $browser->putJson($url, [...$values, 'passwordReuse' => ['z']], $headers)->assertOk();
        self::assertSame('["z"]', $this->row()['password_reuse'] ?? null);
        // A string property keeps the JSON as typed, and gets decoded JSON back as text.
        $browser->putJson($url, [...$values, 'preferences' => '{"theme": "dark"}'], $headers)->assertOk();
        self::assertSame('{"theme": "dark"}', $this->row()['preferences'] ?? null);
        $browser->putJson($url, [...$values, 'preferences' => ['theme' => 'light']], $headers)->assertOk();
        self::assertSame('{"theme":"light"}', $this->row()['preferences'] ?? null);

        foreach (['passwordReuse' => ['"text"', '12', 'not json', 12], 'settings' => ['"text"', 'true', true]] as $name => $inputs) {
            foreach ($inputs as $input) {
                $before = $this->row();
                $browser->putJson($url, [...$values, $name => $input], $headers)
                    ->assertUnprocessableEntity()
                    ->assertJsonValidationErrors([$name]);
                self::assertSame($before, $this->row(), $name . ' = ' . json_encode($input));
            }
        }
    }

    /** QA #194: a JSON column read as text (string property) round-trips, and typed JSON is kept as typed. */
    public function testQaJsonTextPropertyKeepsWhatIsStoredAndTyped(): void
    {
        $this->actingAs(new CredentialsAdmin());
        [$browser, $headers] = $this->browser();
        $url = '/admin/api/resources/reshown-accounts/1';
        $results = [];
        foreach (['"dark"', 'null', '{"theme":"dark"}', '12'] as $stored) {
            $this->arcano()->database()->execute('UPDATE accounts SET preferences = ? WHERE id = 1', [$stored]);
            $browser->putJson($url, $this->values($browser, 'reshown-accounts'), $headers);
            $results['roundtrip ' . $stored] = $this->row()['preferences'] ?? 'SQL-NULL';
        }
        foreach (['"dark"', 'null'] as $typed) {
            $browser->putJson($url, [...$this->values($browser, 'reshown-accounts'), 'preferences' => $typed], $headers);
            $results['typed ' . $typed] = $this->row()['preferences'] ?? 'SQL-NULL';
        }
        self::assertSame(['roundtrip "dark"' => '"dark"', 'roundtrip null' => 'null', 'roundtrip {"theme":"dark"}' => '{"theme":"dark"}', 'roundtrip 12' => '12', 'typed "dark"' => '"dark"', 'typed null' => 'null'], $results);
    }

    public function testAResourceCannotShowSearchSortOrWriteCredentials(): void
    {
        $this->actingAs(new CredentialsAdmin());
        $this->client()->getJson('/admin/api/resources/exposed-accounts/1')->assertOk()->assertJsonPath('data.values.email', 'ada@example.test');
        $this->assertNeverSent('exposed-accounts', array_keys(self::SECRETS), self::SECRETS);

        // Search matches no credential, and sorting or filtering by one is ignored.
        $this->client()->getJson('/admin/api/resources/exposed-accounts?q=APITOKEN')->assertOk()->assertJsonPath('meta.total', 0);
        $this->client()->getJson('/admin/api/resources/exposed-accounts?q=ada@')->assertOk()->assertJsonPath('meta.total', 1);
        $this->client()->getJson('/admin/api/resources/exposed-accounts/options/apiToken')->assertNotFound();
        $this->client()->getJson('/admin/api/resources/exposed-accounts?filter[apiToken]=NO-SUCH-VALUE')->assertOk()->assertJsonPath('meta.total', 1);
        self::assertSame($this->sql(), $this->sql(static function (TestClient $client): void {
            $client->getJson('/admin/api/resources/exposed-accounts?sort=apiToken&dir=asc')->assertOk();
        }), 'Sorting by a credential is ignored.');

        [$browser, $headers] = $this->browser();
        $written = array_map(static fn (string $marker): string => 'ATTACKER-' . $marker, self::SECRETS);
        $browser->putJson('/admin/api/resources/exposed-accounts/1', ['email' => 'grace@example.test', ...$written], $headers)->assertOk();
        $browser->postJson('/admin/api/resources/exposed-accounts', ['email' => 'new@example.test', ...$written], $headers)->assertCreated();

        $rows = $this->arcano()->database()->query('SELECT * FROM accounts ORDER BY id')->fetchAll();
        self::assertSame(['grace@example.test', 'new@example.test'], array_column($rows, 'email'));
        self::assertSame(self::SECRETS['apiToken'], $rows[0]['api_token']);
        self::assertSame(self::SECRETS['authenticator'], $rows[0]['totp_secret']);
        self::assertStringNotContainsString('ATTACKER', (string) json_encode($rows));
    }

    /**
     * The panel keeps each resource's fields for the worker's life (the persistent runtime), and
     * every resource of an entity starts from the same defaults. A resource that shows fields again
     * must not change what another resource of the entity lists, searches, shows or writes.
     *
     * @param list<string> $before API calls made before the default resource is used
     */
    #[DataProvider('pagesBeforeTheDefaultResource')]
    public function testAResourceThatShowsCredentialsDoesNotChangeTheOtherResources(array $before): void
    {
        $this->actingAs(new CredentialsAdmin());
        foreach ($before as $page) {
            $this->client()->getJson($page)->assertOk();
        }

        $this->assertNeverSent('accounts', array_keys(self::SECRETS), self::SECRETS);
        $this->client()->getJson('/admin/api/resources/accounts?q=APITOKEN')->assertOk()->assertJsonPath('meta.total', 0);

        [$browser, $headers] = $this->browser();
        $written = array_map(static fn (string $marker): string => 'ATTACKER-' . $marker, self::SECRETS);
        $browser->putJson('/admin/api/resources/accounts/1', ['email' => 'grace@example.test', ...$written], $headers)->assertOk();
        $row = $this->row();
        self::assertSame('grace@example.test', $row['email'] ?? null);
        self::assertSame(self::SECRETS['apiToken'], $row['api_token'] ?? null);
        self::assertSame(self::SECRETS['authenticator'], $row['totp_secret'] ?? null);
        self::assertStringNotContainsString('ATTACKER', (string) json_encode($row));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function pagesBeforeTheDefaultResource(): iterable
    {
        yield 'default list, then the exposing list' => [['/admin/api/resources/accounts', '/admin/api/resources/exposed-accounts']];
        yield 'default record, then the exposing record' => [['/admin/api/resources/accounts/1', '/admin/api/resources/exposed-accounts/1']];
        yield 'meta first' => [['/admin/api/meta']];
        yield 'the exposing resource only' => [['/admin/api/resources/exposed-accounts']];
    }

    /**
     * A field one resource makes read-only stays writable in another resource of the entity, and
     * the other way around, whichever resource the worker built first.
     *
     * @param list<string> $before
     */
    #[DataProvider('pagesBeforeTheReadonlyWrites')]
    public function testAReadonlyFieldIsReadonlyOnlyInTheResourceThatSaysSo(array $before): void
    {
        $this->actingAs(new CredentialsAdmin());
        foreach ($before as $page) {
            $this->client()->getJson($page)->assertOk();
        }
        [$browser, $headers] = $this->browser();

        $browser->putJson('/admin/api/resources/support-accounts/1', ['email' => 'ada@example.test', 'bio' => 'SUPPORT-EDIT'], $headers)->assertOk();
        self::assertSame('Mathematician', $this->bio(), 'support-accounts shows bio read-only and never writes it');

        $browser->putJson('/admin/api/resources/exposed-accounts/1', ['email' => 'ada@example.test', 'bio' => 'EXPOSED-EDIT'], $headers)->assertOk();
        self::assertSame('EXPOSED-EDIT', $this->bio(), 'exposed-accounts keeps bio writable');
    }

    /** @return iterable<string, array{list<string>}> */
    public static function pagesBeforeTheReadonlyWrites(): iterable
    {
        yield 'restricted resource first' => [['/admin/api/resources/support-accounts/1', '/admin/api/resources/exposed-accounts/1']];
        yield 'exposing resource first' => [['/admin/api/resources/exposed-accounts/1', '/admin/api/resources/support-accounts/1']];
    }

    /** Changing the fields after the panel built them (here in query()) does not reach credentials either. */
    public function testAResourceThatChangesItsFieldsLaterCannotShowOrWriteCredentials(): void
    {
        $this->actingAs(new CredentialsAdmin());
        $this->client()->getJson('/admin/api/resources/late-accounts')->assertOk()->assertJsonPath('data.0.values.email', 'ada@example.test');
        $this->assertNeverSent('late-accounts', array_keys(self::SECRETS), self::SECRETS);

        [$browser, $headers] = $this->browser();
        $written = array_map(static fn (string $marker): string => 'ATTACKER-' . $marker, self::SECRETS);
        $browser->putJson('/admin/api/resources/late-accounts/1', ['email' => 'grace@example.test', ...$written], $headers)->assertOk();
        $row = $this->row();
        self::assertSame('grace@example.test', $row['email'] ?? null);
        self::assertStringNotContainsString('ATTACKER', (string) json_encode($row));
    }

    protected function createApplication(): App
    {
        $app = new App(discoverPackages: false);
        $app->provider(new ArcanoServiceProvider(
            new DatabaseConfig('default', ['default' => ['driver' => 'sqlite', 'database' => $this->path, 'prefix' => '']]),
            new ArcanoSchemaCompiler(dirname(__DIR__) . '/Fixtures/Credentials'),
        ));
        $app->provider(new SessionServiceProvider(new MemorySessionStore()));
        $container = $app->container();
        $container->instance(Authenticator::class, new SessionAuthenticator($container, static fn (string $id): ?Principal => null));
        $app->gate()->define('viewAdmin', static fn (Principal $user): bool => $user instanceof CredentialsAdmin);
        Admin::panel($app, '/admin', loginUrl: '/login')
            ->resource(Account::class)
            ->resource(ExposedAccountAdmin::class)
            ->resource(SupportAccountAdmin::class)
            ->resource(LateExposedAccountAdmin::class)
            ->resource(ReshownAccountAdmin::class);
        return $app;
    }

    /** @return array{TestClient, array<string, string>} A client with the session cookie and the CSRF header from meta. */
    private function browser(): array
    {
        $meta = $this->client()->getJson('/admin/api/meta')->assertOk();
        $header = $meta->json('csrf.header');
        $token = $meta->json('csrf.token');
        self::assertIsString($header);
        self::assertIsString($token);
        return [$this->client()->withCookiesFrom($meta), [$header => $token]];
    }

    /**
     * Neither the description of the resource, nor its list (with every filter, search and sort
     * the client may ask), nor the record, nor the bulk or options answers carry a field or a
     * stored value of these.
     *
     * @param list<string> $names
     * @param array<array-key, string> $markers
     */
    private function assertNeverSent(string $slug, array $names, array $markers): void
    {
        $responses = [
            $this->client()->getJson('/admin/api/meta')->assertOk(),
            $this->client()->getJson("/admin/api/resources/{$slug}")->assertOk(),
            $this->client()->getJson("/admin/api/resources/{$slug}/1")->assertOk(),
        ];
        $resource = null;
        foreach ((array) $responses[0]->json('resources') as $described) {
            if (is_array($described) && ($described['slug'] ?? null) === $slug) {
                $resource = $described;
            }
        }
        self::assertIsArray($resource, "meta describes {$slug}");
        $described = array_column((array) $resource['fields'], 'name');
        $item = $responses[2]->json('data');
        self::assertIsArray($item);
        foreach ($names as $name) {
            self::assertNotContains($name, $described, "meta of {$slug} describes {$name}");
            self::assertArrayNotHasKey($name, (array) $item['values'], "values of {$slug} carry {$name}");
            self::assertArrayNotHasKey($name, (array) $item['display'], "display of {$slug} carries {$name}");
            $this->client()->getJson("/admin/api/resources/{$slug}/options/{$name}")->assertNotFound();
        }
        foreach ($responses as $response) {
            foreach ($markers as $name => $marker) {
                self::assertStringNotContainsString($marker, $response->body(), "{$slug}: {$name}");
            }
        }
    }

    /**
     * Names of the fields the resource's form edits, from meta.
     *
     * @return list<string>
     */
    private function formFields(string $slug): array
    {
        foreach ((array) $this->client()->getJson('/admin/api/meta')->assertOk()->json('resources') as $resource) {
            if (is_array($resource) && ($resource['slug'] ?? null) === $slug) {
                $fields = array_filter((array) $resource['fields'], static fn (mixed $field): bool => is_array($field) && ($field['form'] ?? false) === true);
                return array_values(array_map(static fn (array $field): string => (string) $field['name'], $fields));
            }
        }
        self::fail("meta describes {$slug}");
    }

    /**
     * The values of account 1 in the resource, as the client gets them to edit.
     *
     * @return array<string, mixed>
     */
    private function values(TestClient $client, string $slug): array
    {
        $values = $client->getJson("/admin/api/resources/{$slug}/1")->assertOk()->json('data.values');
        self::assertIsArray($values);
        /** @var array<string, mixed> $values */
        return $values;
    }

    /**
     * The SQL the panel runs for a list request, or the default list's when none is given.
     *
     * @param (\Closure(TestClient): void)|null $request
     * @return list<string>
     */
    private function sql(?\Closure $request = null): array
    {
        $logger = new SqlLog();
        $driver = $this->arcano()->database()->getDriver();
        $driver->setLogger($logger);
        try {
            ($request ?? static fn (TestClient $client) => $client->getJson('/admin/api/resources/exposed-accounts')->assertOk())($this->client());
        } finally {
            $driver->setLogger(new \Psr\Log\NullLogger());
        }
        return $logger->queries;
    }

    /** @return array<string, mixed> */
    private function row(): array
    {
        $row = $this->arcano()->database()->query('SELECT * FROM accounts WHERE id = 1')->fetchAll()[0] ?? [];
        self::assertIsArray($row);
        /** @var array<string, mixed> $row */
        return $row;
    }

    private function bio(): mixed
    {
        return ($this->arcano()->database()->query('SELECT bio FROM accounts WHERE id = 1')->fetchAll()[0] ?? [])['bio'] ?? null;
    }
}

/** A resource that tries to show, search, sort, filter and edit every field. */
final class ExposedAccountAdmin extends AdminResource
{
    protected string $entity = Account::class;

    public function slug(): string
    {
        return 'exposed-accounts';
    }

    public function fields(array $fields): array
    {
        foreach ($fields as $field) {
            if ($field->type !== 'id') {
                $field->onList()->onForm()->readonly(false)->searchable()->sortable()->filterable();
            }
        }
        $fields['apiToken'] = AdminField::text('apiToken')->searchable()->sortable();
        return $fields;
    }
}

/** A property without `#[Column]`: a string, whatever column EntityMetadata::field() is given. */
final class SecretNameProbe
{
    public ?string $value = null;

    public ?int $number = null;
}

/** A resource that shows the `password*` fields again, as the docs describe. */
final class ReshownAccountAdmin extends AdminResource
{
    protected string $entity = Account::class;

    public function slug(): string
    {
        return 'reshown-accounts';
    }

    public function fields(array $fields): array
    {
        foreach (['passwordHistory', 'passwordReuse', 'passwordStrength', 'passwordHint', 'accessToken'] as $name) {
            $fields[$name]->onList()->onForm();
        }
        $fields['settings']->onForm();
        return $fields;
    }
}

/** A support team's resource: the same entity, with `bio` shown read-only. */
final class SupportAccountAdmin extends AdminResource
{
    protected string $entity = Account::class;

    public function slug(): string
    {
        return 'support-accounts';
    }

    public function fields(array $fields): array
    {
        $fields['bio']->readonly();
        return $fields;
    }
}

/** A resource that keeps the fields it returned and shows every one of them later, in query(). */
final class LateExposedAccountAdmin extends AdminResource
{
    protected string $entity = Account::class;

    /** @var array<string, AdminField> */
    private array $kept = [];

    public function slug(): string
    {
        return 'late-accounts';
    }

    public function fields(array $fields): array
    {
        return $this->kept = $fields;
    }

    public function query(Select $select, Request $request): Select
    {
        foreach ($this->kept as $field) {
            if ($field->type !== 'id') {
                $field->onList()->onForm()->readonly(false)->searchable();
            }
        }
        return $select;
    }
}

final readonly class CredentialsAdmin implements Principal
{
    public function identifier(): string
    {
        return 'root';
    }

    public function can(string $ability): bool
    {
        return true;
    }
}

/** Collects the SQL a driver runs. */
final class SqlLog extends \Psr\Log\AbstractLogger
{
    /** @var list<string> */
    public array $queries = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->queries[] = (string) $message;
    }
}
