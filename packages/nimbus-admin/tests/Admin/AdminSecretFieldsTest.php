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
use Nimbus\Testing\TestResponse;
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
        $list = $this->client()->get('/admin/accounts')->assertOk()->assertSee('ada@example.test');
        $form = $this->client()->get('/admin/accounts/1/edit')->assertOk()->assertSee('value="ada@example.test"', false);

        foreach ([$list, $form] as $page) {
            foreach (self::SECRETS as $name => $marker) {
                self::assertStringNotContainsString($marker, $page->body(), $name);
                self::assertStringNotContainsString('name="' . $name . '"', $page->body(), $name);
            }
        }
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
        $list = $this->client()->get('/admin/accounts')->assertOk()->assertSee('ada@example.test');
        [$browser, $token] = $this->browser('/admin/accounts/1/edit');
        $form = $browser->get('/admin/accounts/1/edit')->assertOk()->assertSee('name="passwordVersion"', false);
        foreach ([$list, $form] as $page) {
            self::assertStringNotContainsString('PWHISTORY-VALUE', $page->body());
            self::assertStringNotContainsString('PWREUSE-VALUE', $page->body());
            self::assertStringNotContainsString('PWHINT-VALUE', $page->body());
            foreach (array_keys(self::PASSWORD_PREFIXED) as $name) {
                self::assertStringNotContainsString('name="' . $name . '"', $page->body(), $name);
            }
        }

        // The default resource does not write them either.
        $browser->post('/admin/accounts/1', ['_token' => $token, '_method' => 'PUT', 'email' => 'grace@example.test',
            'passwordHistory' => 'ATTACKER', 'passwordReuse' => '["ATTACKER"]', 'passwordStrength' => 'weak', 'passwordHint' => 'ATTACKER'])
            ->assertRedirect('/admin/accounts');
        $row = $this->arcano()->database()->query('SELECT * FROM accounts WHERE id = 1')->fetchAll()[0] ?? [];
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
        $list = $this->client()->get('/admin/accounts')->assertOk()->assertSee('ada@example.test')->assertSee('31');
        [$browser, $token] = $this->browser('/admin/accounts/1/edit');
        $form = $browser->get('/admin/accounts/1/edit')->assertOk()
            ->assertSee('name="tokenCount"', false)->assertSee('name="tokenExpiresAt"', false);
        foreach ([$list, $form] as $page) {
            foreach (self::SECRET_NAMED as $name => $marker) {
                self::assertStringNotContainsString($marker, $page->body(), $name);
                self::assertStringNotContainsString('name="' . $name . '"', $page->body(), $name);
            }
        }
        // The default resource does not write them either.
        $browser->post('/admin/accounts/1', ['_token' => $token, '_method' => 'PUT', 'email' => 'grace@example.test',
            'tokenCount' => '32', ...array_map(static fn (): string => 'ATTACKER', self::SECRET_NAMED)])
            ->assertRedirect('/admin/accounts');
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
     * A resource that shows the `password*` fields again gets their values in the form, and
     * saving the form as the browser sends it, with only the e-mail changed, changes no other
     * column. A `password` input is rendered empty: left blank, it keeps the value.
     */
    public function testAResourceThatShowsPasswordPrefixedFieldsAgainKeepsTheirValuesOnSave(): void
    {
        $this->actingAs(new CredentialsAdmin());
        [$browser, $token] = $this->browser('/admin/reshown-accounts/1/edit');
        $page = $browser->get('/admin/reshown-accounts/1/edit')->assertOk();
        $form = self::renderedForm($page->body());
        self::assertSame('PWHISTORY-VALUE', $form['passwordHistory'] ?? null);
        self::assertSame(['PWREUSE-VALUE'], json_decode($form['passwordReuse'] ?? '', true));
        self::assertSame('strong', $form['passwordStrength'] ?? null);
        self::assertSame('', $form['passwordHint'] ?? null, 'A password input is rendered empty.');
        self::assertSame('', $form['accessToken'] ?? null, 'A secret-named string is a password input too.');
        $before = $this->row();

        $form['email'] = 'grace@example.test';
        $browser->post('/admin/reshown-accounts/1', ['_token' => $token, '_method' => 'PUT', ...$form])
            ->assertRedirect('/admin/reshown-accounts');
        self::assertSame(array_replace($before, ['email' => 'grace@example.test']), $this->row());

        // A value typed in the password input is written.
        $browser->post('/admin/reshown-accounts/1', ['_token' => $token, '_method' => 'PUT', ...$form, 'passwordHint' => 'NEW-HINT'])
            ->assertRedirect('/admin/reshown-accounts');
        self::assertSame('NEW-HINT', $this->row()['password_hint'] ?? null);
    }

    /**
     * JSON typed in a `json` field is saved, and JSON the property cannot hold (text for an
     * `array` property) or text that is not JSON is a validation error, never a 500.
     */
    public function testJsonThatThePropertyCannotHoldIsAValidationError(): void
    {
        $this->actingAs(new CredentialsAdmin());
        [$browser, $token] = $this->browser('/admin/reshown-accounts/1/edit');
        $form = self::renderedForm($browser->get('/admin/reshown-accounts/1/edit')->assertOk()->body());

        $browser->post('/admin/reshown-accounts/1', ['_token' => $token, '_method' => 'PUT', ...$form, 'passwordReuse' => '["x", "y"]'])
            ->assertRedirect('/admin/reshown-accounts');
        self::assertSame('["x","y"]', $this->row()['password_reuse'] ?? null);
        // A string property keeps the JSON as typed.
        $browser->post('/admin/reshown-accounts/1', ['_token' => $token, '_method' => 'PUT', ...$form, 'preferences' => '{"theme": "dark"}'])
            ->assertRedirect('/admin/reshown-accounts');
        self::assertSame('{"theme": "dark"}', $this->row()['preferences'] ?? null);

        foreach (['passwordReuse' => ['"text"', '12', 'not json'], 'settings' => ['"text"', 'true']] as $name => $inputs) {
            foreach ($inputs as $input) {
                $before = $this->row();
                $browser->post('/admin/reshown-accounts/1', ['_token' => $token, '_method' => 'PUT', ...$form, $name => $input])
                    ->assertRedirect('/admin/reshown-accounts/1/edit');
                self::assertSame($before, $this->row(), "{$name} = {$input}");
                $browser->get('/admin/reshown-accounts/1/edit')->assertOk()
                    ->assertSee('id="field-' . $name . '-error"', false);
            }
        }
    }

    /** QA #194: a JSON column read as text (string property) round-trips, and typed JSON is kept as typed. */
    public function testQaJsonTextPropertyKeepsWhatIsStoredAndTyped(): void
    {
        $this->actingAs(new CredentialsAdmin());
        [$browser, $token] = $this->browser('/admin/reshown-accounts/1/edit');
        $results = [];
        foreach (['"dark"', 'null', '{"theme":"dark"}', '12'] as $stored) {
            $this->arcano()->database()->execute('UPDATE accounts SET preferences = ? WHERE id = 1', [$stored]);
            $form = self::renderedForm($browser->get('/admin/reshown-accounts/1/edit')->assertOk()->body());
            $browser->post('/admin/reshown-accounts/1', ['_token' => $token, '_method' => 'PUT', ...$form]);
            $results['roundtrip ' . $stored] = $this->row()['preferences'] ?? 'SQL-NULL';
        }
        foreach (['"dark"', 'null'] as $typed) {
            $form = self::renderedForm($browser->get('/admin/reshown-accounts/1/edit')->assertOk()->body());
            $browser->post('/admin/reshown-accounts/1', ['_token' => $token, '_method' => 'PUT', ...$form, 'preferences' => $typed]);
            $results['typed ' . $typed] = $this->row()['preferences'] ?? 'SQL-NULL';
        }
        self::assertSame(['roundtrip "dark"' => '"dark"', 'roundtrip null' => 'null', 'roundtrip {"theme":"dark"}' => '{"theme":"dark"}', 'roundtrip 12' => '12', 'typed "dark"' => '"dark"', 'typed null' => 'null'], $results);
    }

    public function testAResourceCannotShowSearchSortOrWriteCredentials(): void
    {
        $this->actingAs(new CredentialsAdmin());
        $list = $this->client()->get('/admin/exposed-accounts')->assertOk()->assertSee('ada@example.test');
        [$browser, $token] = $this->browser('/admin/exposed-accounts/1/edit');
        $form = $browser->get('/admin/exposed-accounts/1/edit')->assertOk();
        foreach ([$list, $form] as $page) {
            foreach (self::SECRETS as $name => $marker) {
                self::assertStringNotContainsString($marker, $page->body(), $name);
            }
        }

        // Search matches no credential, and sorting or filtering by one is ignored.
        $this->client()->get('/admin/exposed-accounts?q=APITOKEN')->assertOk()->assertDontSee('ada@example.test');
        $this->client()->get('/admin/exposed-accounts?sort=apiToken&dir=asc')->assertOk()->assertDontSee('aria-sort="ascending"', false);
        $this->client()->get('/admin/exposed-accounts?f[apiToken]=APITOKEN-VALUE')->assertOk()->assertSee('ada@example.test');

        $written = array_map(static fn (string $marker): string => 'ATTACKER-' . $marker, self::SECRETS);
        $browser->post('/admin/exposed-accounts/1', ['_token' => $token, '_method' => 'PUT', 'email' => 'grace@example.test', ...$written])
            ->assertRedirect('/admin/exposed-accounts');
        $browser->post('/admin/exposed-accounts', ['_token' => $token, 'email' => 'new@example.test', ...$written])
            ->assertRedirect('/admin/exposed-accounts');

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
     * @param list<string> $before pages opened before the default resource is used
     */
    #[DataProvider('pagesBeforeTheDefaultResource')]
    public function testAResourceThatShowsCredentialsDoesNotChangeTheOtherResources(array $before): void
    {
        $this->actingAs(new CredentialsAdmin());
        foreach ($before as $page) {
            $this->client()->get($page)->assertOk();
        }

        $list = $this->client()->get('/admin/accounts')->assertOk()->assertSee('ada@example.test');
        [$browser, $token] = $this->browser('/admin/accounts/1/edit');
        $form = $browser->get('/admin/accounts/1/edit')->assertOk();
        foreach ([$list, $form] as $page) {
            foreach (self::SECRETS as $name => $marker) {
                self::assertStringNotContainsString($marker, $page->body(), $name);
                self::assertStringNotContainsString('name="' . $name . '"', $page->body(), $name);
            }
        }
        $this->client()->get('/admin/accounts?q=APITOKEN')->assertOk()->assertDontSee('ada@example.test');

        $written = array_map(static fn (string $marker): string => 'ATTACKER-' . $marker, self::SECRETS);
        $browser->post('/admin/accounts/1', ['_token' => $token, '_method' => 'PUT', 'email' => 'grace@example.test', ...$written])
            ->assertRedirect('/admin/accounts');
        $row = $this->arcano()->database()->query('SELECT * FROM accounts WHERE id = 1')->fetchAll()[0] ?? [];
        self::assertSame('grace@example.test', $row['email'] ?? null);
        self::assertSame(self::SECRETS['apiToken'], $row['api_token'] ?? null);
        self::assertSame(self::SECRETS['authenticator'], $row['totp_secret'] ?? null);
        self::assertStringNotContainsString('ATTACKER', (string) json_encode($row));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function pagesBeforeTheDefaultResource(): iterable
    {
        yield 'default list, then the exposing list' => [['/admin/accounts', '/admin/exposed-accounts']];
        yield 'default form, then the exposing form' => [['/admin/accounts/1/edit', '/admin/exposed-accounts/1/edit']];
        yield 'the exposing resource only' => [['/admin/exposed-accounts']];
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
            $this->client()->get($page)->assertOk();
        }
        [$browser, $token] = $this->browser('/admin/support-accounts/1/edit');

        $browser->post('/admin/support-accounts/1', ['_token' => $token, '_method' => 'PUT', 'email' => 'ada@example.test', 'bio' => 'SUPPORT-EDIT'])
            ->assertRedirect('/admin/support-accounts');
        self::assertSame('Mathematician', $this->bio(), 'support-accounts shows bio read-only and never writes it');

        $browser->post('/admin/exposed-accounts/1', ['_token' => $token, '_method' => 'PUT', 'email' => 'ada@example.test', 'bio' => 'EXPOSED-EDIT'])
            ->assertRedirect('/admin/exposed-accounts');
        self::assertSame('EXPOSED-EDIT', $this->bio(), 'exposed-accounts keeps bio writable');
    }

    /** @return iterable<string, array{list<string>}> */
    public static function pagesBeforeTheReadonlyWrites(): iterable
    {
        yield 'restricted resource first' => [['/admin/support-accounts/1/edit', '/admin/exposed-accounts/1/edit']];
        yield 'exposing resource first' => [['/admin/exposed-accounts/1/edit', '/admin/support-accounts/1/edit']];
    }

    /** Changing the fields after the panel built them (here in query()) does not reach credentials either. */
    public function testAResourceThatChangesItsFieldsLaterCannotShowOrWriteCredentials(): void
    {
        $this->actingAs(new CredentialsAdmin());
        $list = $this->client()->get('/admin/late-accounts')->assertOk()->assertSee('ada@example.test');
        [$browser, $token] = $this->browser('/admin/late-accounts/1/edit');
        $form = $browser->get('/admin/late-accounts/1/edit')->assertOk();
        foreach ([$list, $form] as $page) {
            foreach (self::SECRETS as $name => $marker) {
                self::assertStringNotContainsString($marker, $page->body(), $name);
                self::assertStringNotContainsString('name="' . $name . '"', $page->body(), $name);
            }
        }

        $written = array_map(static fn (string $marker): string => 'ATTACKER-' . $marker, self::SECRETS);
        $browser->post('/admin/late-accounts/1', ['_token' => $token, '_method' => 'PUT', 'email' => 'grace@example.test', ...$written])
            ->assertRedirect('/admin/late-accounts');
        $row = $this->arcano()->database()->query('SELECT * FROM accounts WHERE id = 1')->fetchAll()[0] ?? [];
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

    /** @return array{TestClient, string} A client with the session of the page and its CSRF token. */
    private function browser(string $page): array
    {
        $response = $this->client()->get($page)->assertOk();
        return [$this->client()->withCookiesFrom($response), self::token($response)];
    }

    private static function token(TestResponse $response): string
    {
        preg_match('/name="_token" value="([a-f0-9]{40})"/', $response->body(), $match);
        self::assertArrayHasKey(1, $match, 'The page has a CSRF field.');
        return $match[1] ?? '';
    }

    /** @return array<string, mixed> */
    private function row(): array
    {
        $row = $this->arcano()->database()->query('SELECT * FROM accounts WHERE id = 1')->fetchAll()[0] ?? [];
        self::assertIsArray($row);
        /** @var array<string, mixed> $row */
        return $row;
    }

    /**
     * The fields of a rendered form as the browser sends them: inputs with their value, the
     * text of each textarea and the selected option of each select.
     *
     * @return array<string, string>
     */
    private static function renderedForm(string $html): array
    {
        $decode = static fn (string $text): string => html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $form = [];
        preg_match_all('/<input\b([^>]*)>/', $html, $inputs);
        foreach ($inputs[1] as $attributes) {
            if (preg_match('/\bname="([^"]*)"/', $attributes, $name) === 1 && preg_match('/\btype="(?:hidden|checkbox|submit)"/', $attributes) !== 1) {
                $form[$name[1]] = preg_match('/\bvalue="([^"]*)"/', $attributes, $value) === 1 ? $decode($value[1]) : '';
            }
        }
        preg_match_all('/<textarea\b[^>]*\bname="([^"]*)"[^>]*>(.*?)<\/textarea>/s', $html, $areas, PREG_SET_ORDER);
        foreach ($areas as $area) {
            $form[$area[1]] = $decode($area[2]);
        }
        preg_match_all('/<select\b[^>]*\bname="([^"]*)"[^>]*>(.*?)<\/select>/s', $html, $selects, PREG_SET_ORDER);
        foreach ($selects as $select) {
            $form[$select[1]] = preg_match('/<option value="([^"]*)"\s+selected/', $select[2], $chosen) === 1 ? $decode($chosen[1]) : '';
        }
        return $form;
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
