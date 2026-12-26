<?php

declare(strict_types=1);

namespace Nimbus\Tests\Audit;

use Arcano\ORM\Mapper\Mapper;
use Arcano\ORM\Schema;
use Nimbus\App;
use Nimbus\Audit\Auditable;
use Nimbus\Audit\AuditLog;
use Nimbus\Audit\AuditObserver;
use Nimbus\Audit\AuditServiceProvider;
use Nimbus\Audit\AuditTablesMigration;
use Nimbus\Audit\PendingActivity;
use Nimbus\Auth\AuthContext;
use Nimbus\Auth\TokenPrincipal;
use Nimbus\Console\Kernel;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Database\ArcanoMigrationManager;
use Nimbus\Database\EntityChange;
use Nimbus\Database\EntityChangeType;
use Nimbus\Database\EntityFields;
use Nimbus\Tests\Database\ArcanoTestDatabase;
use Pam\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;

use function Nimbus\Audit\activity;

#[CoversClass(AuditLog::class)]
#[CoversClass(AuditObserver::class)]
#[CoversClass(AuditServiceProvider::class)]
#[CoversClass(PendingActivity::class)]
final class AuditLogTest extends TestCase
{
    private string $directory;

    private ArcanoDatabaseProvider $databases;

    private ArcanoMigrationManager $migrations;

    private Container $container;

    private ArcanoManager $arcano;

    private int $now = 1_700_000_000;

    /** Columns of the secrets in AuditLog::ALWAYS_EXCLUDED, mapped to camelCase properties. */
    private const array ACCOUNT_SECRET_COLUMNS = [
        'password_hash',
        'remember_token',
        'api_token',
        'token_hash',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'secret',
    ];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/nimbus-audit-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/migrations', 0o777, true);
        $this->databases = new ArcanoDatabaseProvider(ArcanoTestDatabase::config($this->directory . '/audit.sqlite'));
        $this->migrations = new ArcanoMigrationManager($this->databases, $this->directory . '/migrations');
        $this->migrations->publish('create_activity_log', AuditTablesMigration::class);
        $this->migrations->migrate();
        $this->container = new Container();
        $this->arcano = new ArcanoManager($this->databases, [
            AuditedPost::class => self::role('audited_post', 'audited_posts'),
            PlainNote::class => self::role('plain_note', 'plain_notes'),
            AuditedAccount::class => self::accountRole(),
            AuditedCredential::class => self::credentialRole(),
        ], $this->container);
        $database = $this->arcano->database();
        foreach (['audited_posts', 'plain_notes'] as $table) {
            $database->execute("DROP TABLE IF EXISTS {$table}");
            $database->execute("CREATE TABLE {$table} (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, password_hash TEXT NOT NULL, internal TEXT NOT NULL, owner_email TEXT NOT NULL)");
        }
        $database->execute('DROP TABLE IF EXISTS audited_credentials');
        $database->execute('CREATE TABLE audited_credentials (id INTEGER PRIMARY KEY AUTOINCREMENT, label TEXT NOT NULL, '
            . 'password_reset_token TEXT, password_history TEXT, password_changed_at TEXT, password_hash TEXT NOT NULL, '
            . 'password_version INTEGER, password_strength TEXT)');
        $database->execute('DROP TABLE IF EXISTS audited_accounts');
        $database->execute('CREATE TABLE audited_accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, number TEXT NOT NULL, '
            . implode(', ', array_map(static fn (string $column): string => "{$column} TEXT NOT NULL", self::ACCOUNT_SECRET_COLUMNS))
            . ', internal_notes TEXT NOT NULL, customer_email TEXT NOT NULL)');
    }

    protected function tearDown(): void
    {
        AuditLog::setDefault(null);
        $this->arcano->database()->execute('DROP TABLE IF EXISTS audited_posts');
        $this->arcano->database()->execute('DROP TABLE IF EXISTS plain_notes');
        $this->arcano->database()->execute('DROP TABLE IF EXISTS audited_accounts');
        $this->arcano->database()->execute('DROP TABLE IF EXISTS audited_credentials');
        $this->migrations->rollback();
        $this->databases->releaseCurrent();
        $this->databases->disconnectIdle();
        foreach (glob($this->directory . '/migrations/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->directory . '/migrations');
        @unlink($this->directory . '/audit.sqlite');
        @rmdir($this->directory);
    }

    public function testEntityChangesAreRecordedWithCauserExclusionsAndMasks(): void
    {
        $log = $this->log(recordRequest: true);
        $this->arcano->observe(new AuditObserver($log));

        $this->container->beginScope([Request::class => new Request('POST', '/posts', [], ['user-agent' => ['Tests/1.0']], '')]);
        $this->container->scopedInstance(AuthContext::class, new AuthContext(new TokenPrincipal('user:7', ['*'], 'j')));
        $post = new AuditedPost();
        $post->title = 'Draft';
        $post->password_hash = 'hash-1';
        $post->internal = 'x';
        $post->owner_email = 'ada@example.com';
        $this->arcano->entityManager()->persist($post)->run();
        $post->title = 'Published';
        $post->owner_email = 'grace@example.com';
        $this->arcano->entityManager()->persist($post)->run();
        $post->password_hash = 'hash-2';
        $post->internal = 'y';
        $this->arcano->entityManager()->persist($post)->run();
        $note = new PlainNote();
        $note->title = 'Not audited';
        $this->arcano->entityManager()->persist($note)->run();
        $this->container->endScope();

        $this->container->beginScope();
        $this->arcano->entityManager()->delete($post)->run();
        $this->container->endScope();

        $entries = $log->forSubject('audited_post', (string) $post->id);
        self::assertSame(['deleted', 'updated', 'created'], array_map(static fn ($entry): ?string => $entry->event, $entries));
        [$deleted, $updated, $created] = $entries;
        self::assertSame(['id' => $post->id, 'title' => 'Draft', 'owner_email' => '***'], $created->attributes());
        self::assertSame('user:7', $created->causer);
        self::assertSame('Tests/1.0', $created->userAgent);
        self::assertSame(['title' => 'Draft', 'owner_email' => '***'], $updated->old());
        self::assertSame(['title' => 'Published', 'owner_email' => '***'], $updated->attributes());
        self::assertNull($deleted->causer, 'The causer of one request does not leak into the next.');
        self::assertSame(['id' => $post->id, 'title' => 'Published', 'owner_email' => '***'], $deleted->old());
        self::assertSame([], $log->forSubject('plain_note'));
        self::assertCount(2, $log->causedBy('user:7'));
        $encoded = json_encode(array_map(static fn ($entry): array => $entry->properties, $entries), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('hash-', $encoded, 'Secrets are never recorded.');
    }

    public function testEntriesRollBackWithTheCallerAndFailuresDoNotBreakIt(): void
    {
        $log = $this->log();
        $this->arcano->observe(new AuditObserver($log));
        $database = $this->arcano->database();

        $database->begin();
        $post = new AuditedPost();
        $post->title = 'Rolled back';
        $this->arcano->entityManager()->persist($post)->run();
        $database->rollback();
        self::assertSame([], $log->inLog('default'), 'The entry rolls back with the application transaction.');
        $this->arcano->orm()->getHeap()->clean();

        $errors = (string) tempnam(sys_get_temp_dir(), 'audit-errors');
        $previous = ini_set('error_log', $errors);
        $database->execute('ALTER TABLE activity_log RENAME TO activity_log_moved');
        try {
            $database->begin();
            $kept = new AuditedPost();
            $kept->title = 'Kept';
            $this->arcano->entityManager()->persist($kept)->run();
            $database->commit();
        } finally {
            $database->execute('ALTER TABLE activity_log_moved RENAME TO activity_log');
            ini_set('error_log', $previous === false ? '' : $previous);
        }
        self::assertSame(1, $database->select()->from('audited_posts')->where('title', 'Kept')->count());
        $logged = (string) file_get_contents($errors);
        @unlink($errors);
        self::assertStringContainsString('the created of ' . AuditedPost::class . ' was not recorded', $logged);
        self::assertStringNotContainsString('Kept', $logged, 'No values reach the error log.');
    }

    public function testManualEntriesQueriesAndPruning(): void
    {
        $app = new App(discoverPackages: false);
        $app->container()->instance(ArcanoDatabaseProvider::class, $this->databases);
        $app->container()->instance(ArcanoManager::class, $this->arcano);
        $app->container()->instance(AuditLog::class, $this->log());
        $app->provider(new AuditServiceProvider());
        $app->boot();
        self::assertNotSame([], $this->arcano->observers());

        $this->container->beginScope();
        $this->container->scopedInstance(AuthContext::class, new AuthContext(new TokenPrincipal('user:1', ['*'], 'a')));
        $id = activity('billing')->performedOn('invoice', 42)->withProperties(['total' => 10])->withProperty('currency', 'BRL')
            ->event('sent')->log('Invoice sent');
        activity()->causedBy('system')->log('Nightly job');
        $this->container->endScope();

        $billing = AuditLog::default()->inLog('billing');
        self::assertCount(1, $billing);
        self::assertSame($id, $billing[0]->id);
        self::assertSame(['total' => 10, 'currency' => 'BRL'], $billing[0]->properties);
        self::assertSame('user:1', $billing[0]->causer);
        self::assertSame('invoice', $billing[0]->subjectType);
        self::assertSame('42', $billing[0]->subjectId);
        self::assertCount(1, AuditLog::default()->causedBy('system'));

        $this->now += 40 * 86_400;
        $console = new Kernel($app, sys_get_temp_dir());
        self::assertSame(0, $console->call('audit:prune', ['--days' => '30', '--log' => 'billing']));
        self::assertSame([], AuditLog::default()->inLog('billing'));
        self::assertCount(1, AuditLog::default()->inLog('default'));
        self::assertSame(1, AuditLog::default()->prune(30));
    }

    public function testCamelCaseFieldsMatchSecretsExclusionsAndMasksByColumnName(): void
    {
        $log = $this->log();
        $this->arcano->observe(new AuditObserver($log));

        $account = new AuditedAccount();
        $account->number = 'INV-1';
        $account->fill('1');
        $this->arcano->entityManager()->persist($account)->run();
        $account->number = 'INV-2';
        $account->fill('2');
        $this->arcano->entityManager()->persist($account)->run();
        $account->fill('3');
        $this->arcano->entityManager()->persist($account)->run();
        $this->arcano->entityManager()->delete($account)->run();

        $entries = $log->forSubject('audited_account', (string) $account->id);
        self::assertSame(['deleted', 'updated', 'updated', 'created'], array_map(static fn ($entry): ?string => $entry->event, $entries));
        [$deleted, $maskedOnly, $updated, $created] = $entries;
        self::assertSame(['id' => $account->id, 'number' => 'INV-1', 'customerEmail' => '***'], $created->attributes());
        self::assertSame(['number' => 'INV-1', 'customerEmail' => '***'], $updated->old());
        self::assertSame(['number' => 'INV-2', 'customerEmail' => '***'], $updated->attributes());
        self::assertSame(['customerEmail' => '***'], $maskedOnly->attributes(), 'A masked field records that it changed.');
        self::assertSame(['id' => $account->id, 'number' => 'INV-2', 'customerEmail' => '***'], $deleted->old());
        $encoded = json_encode(array_map(static fn ($entry): array => $entry->properties, $entries), JSON_THROW_ON_ERROR);
        self::assertDoesNotMatchRegularExpression('/(SECRET|NOTES|EMAIL)-VALUE/', $encoded, 'No secret, excluded or masked value is recorded.');
    }

    /**
     * Fields named `password*` that hold text or a list are recorded as `***` (they changed,
     * not their value); a date or a number is recorded as it is, and a secret is not recorded.
     */
    public function testPasswordPrefixedTextAndListsAreMaskedAndDatesAndNumbersKept(): void
    {
        $log = $this->log();
        $this->arcano->observe(new AuditObserver($log));

        $credential = new AuditedCredential();
        $credential->label = 'ada';
        $credential->passwordResetToken = 'RESET-VALUE-1';
        $credential->passwordHistory = ['HISTORY-VALUE-1'];
        $credential->passwordChangedAt = new \DateTimeImmutable('2026-12-10 05:00:00', new \DateTimeZone('UTC'));
        $credential->passwordHash = 'SECRET-VALUE-1';
        $credential->passwordVersion = 1;
        $this->arcano->entityManager()->persist($credential)->run();
        $credential->passwordResetToken = 'RESET-VALUE-2';
        $credential->passwordHistory = ['HISTORY-VALUE-1', 'HISTORY-VALUE-2'];
        $credential->passwordChangedAt = new \DateTimeImmutable('2026-12-10 06:00:00', new \DateTimeZone('UTC'));
        $credential->passwordHash = 'SECRET-VALUE-2';
        $credential->passwordVersion = 2;
        $this->arcano->entityManager()->persist($credential)->run();

        [$updated, $created] = $log->forSubject('audited_credential', (string) $credential->id);
        self::assertSame('created', $created->event);
        self::assertSame([
            'id' => $credential->id,
            'label' => 'ada',
            'passwordResetToken' => '***',
            'passwordHistory' => '***',
            'passwordChangedAt' => '2026-12-10T05:00:00.000+00:00',
            'passwordVersion' => 1,
            'passwordStrength' => null,
        ], $created->attributes());
        self::assertSame('updated', $updated->event);
        self::assertSame(
            ['passwordResetToken' => '***', 'passwordHistory' => '***', 'passwordChangedAt' => '2026-12-10T05:00:00.000+00:00', 'passwordVersion' => 1],
            $updated->old(),
        );
        self::assertSame(
            ['passwordResetToken' => '***', 'passwordHistory' => '***', 'passwordChangedAt' => '2026-12-10T06:00:00.000+00:00', 'passwordVersion' => 2],
            $updated->attributes(),
        );
        $encoded = json_encode([$created->properties, $updated->properties], JSON_THROW_ON_ERROR);
        self::assertDoesNotMatchRegularExpression('/(RESET|HISTORY|SECRET)-VALUE/', $encoded);
    }

    /**
     * A `password*` object other than a date or an enum may wrap a credential: a `Stringable`
     * or `JsonSerializable` value (alone or in a union) is masked when recorded and when an
     * older entry is scrubbed. A date that is also `Stringable` stays a date on both sides.
     */
    public function testPasswordPrefixedObjectsAreMaskedWhenRecordedAndScrubbed(): void
    {
        $log = $this->log();
        $credential = new AuditedCredential();
        $credential->id = 9;
        $rotatedAt = new StringableDate('2026-12-10 07:00:00', new \DateTimeZone('UTC'));
        $values = [
            'id' => 9,
            'passwordPepper' => new PepperSecret('PEPPER-RECORD'),
            'passwordPayload' => new PepperPayload('PAYLOAD-RECORD'),
            'passwordCode' => new PepperSecret('CODE-RECORD'),
            'passwordRotatedAt' => $rotatedAt,
            'passwordExpiresAt' => $rotatedAt,
            'passwordStrength' => QaStrength::Weak,
            'passwordVersion' => 3,
        ];
        $recorded = $log->recordChange(new EntityChange(EntityChangeType::Created, 'audited_credential', $credential, [], $values));
        self::assertIsInt($recorded);
        $date = '2026-12-10T07:00:00.000+00:00';
        $expected = [
            'id' => 9,
            'passwordPepper' => '***',
            'passwordPayload' => '***',
            'passwordCode' => '***',
            'passwordRotatedAt' => $date,
            'passwordExpiresAt' => $date,
            'passwordStrength' => 'weakmark',
            'passwordVersion' => 3,
        ];
        self::assertSame(['attributes' => $expected], $this->properties()[$recorded]);

        // An entry recorded before the masking, with the objects as text.
        $legacy = $log->write('default', 'updated', 'audited_credential updated', 'audited_credential', '9', ['attributes' => [
            'passwordPepper' => 'PEPPER-LEGACY',
            'passwordPayload' => '{"token":"PAYLOAD-LEGACY"}',
            'passwordCode' => 'CODE-LEGACY',
            'passwordRotatedAt' => $date,
            'passwordExpiresAt' => $date,
            'passwordStrength' => 'weakmark',
            'passwordVersion' => 3,
        ]], null);

        self::assertSame(['changed' => 1, 'scanned' => 2], $log->scrub());
        $after = $this->properties();
        self::assertSame(['attributes' => $expected], $after[$recorded], 'Scrub leaves the entry recorded now as it is.');
        self::assertSame(['attributes' => array_diff_key($expected, ['id' => true])], $after[$legacy]);
        self::assertDoesNotMatchRegularExpression('/(PEPPER|PAYLOAD|CODE)-(RECORD|LEGACY)/', json_encode($after, JSON_THROW_ON_ERROR));
    }

    /**
     * #518: a field whose name contains password, secret, token, apikey, privatekey or
     * credential is masked like a password* field, and so is such a key inside a value recorded
     * as JSON (an array, JSON text), when recorded and when an older entry is scrubbed. Dates
     * and numbers under those names stay readable. `tokenizer` and `secretary` match too, by
     * decision: their text is masked (AuditLog::SECRET_NAME_PARTS).
     */
    public function testANestedSecretNamedDateOrNumberIsKept(): void
    {
        $log = $this->log();
        $credential = new AuditedCredential();
        $credential->id = 13;
        $settings = ['smtp' => ['passwordChangedAt' => '2026-12-10T08:00:00.000+00:00', 'tokenTtl' => 60, 'password' => 'NESTED-SECRET']];

        $recorded = $log->recordChange(new EntityChange(
            EntityChangeType::Created,
            'audited_credential',
            $credential,
            [],
            ['id' => 13, 'settings' => $settings],
        ));

        self::assertIsInt($recorded);
        self::assertSame(
            '{"smtp":{"passwordChangedAt":"2026-12-10T08:00:00.000+00:00","tokenTtl":60,"password":"***"}}',
            $this->properties()[$recorded]['attributes']['settings'],
        );
    }

    public function testSecretNamedFieldsAndNestedKeysAreMaskedWhenRecordedAndScrubbed(): void
    {
        $log = $this->log();
        $credential = new AuditedCredential();
        $credential->id = 11;
        $expiresAt = new \DateTimeImmutable('2026-12-10 08:00:00', new \DateTimeZone('UTC'));
        $settings = static fn (string $round): array => [
            'smtp' => ['host' => 'mail.example.test', 'port' => 587, 'password' => "NESTED-{$round}"],
            'theme' => 'dark',
            'hooks' => [['url' => 'https://hooks.example.test/a', 'signingSecret' => "LIST-{$round}", 'tokenTtl' => 60]],
        ];
        $payload = static fn (string $round): string => '{"auth":{"refresh_token":"TEXT-' . $round . '","expiresIn":3600}}';
        $values = static fn (string $round, mixed $settings, mixed $expiresAt): array => [
            'accessToken' => "ACCESS-{$round}",
            'clientSecret' => "CLIENT-{$round}",
            'smtpPassword' => "SMTP-{$round}",
            'webhook_secret' => "WEBHOOK-{$round}",
            'apiKey' => "APIKEY-{$round}",
            'privateKey' => "PRIVATE-{$round}",
            'oauthCredentials' => ['refresh' => "CRED-{$round}"],
            'settings' => $settings,
            'payload' => $payload($round),
            'tokenExpiresAt' => $expiresAt,
            'tokenCount' => 3,
            'tokenizer' => 'standard',
            'secretary' => 'Ana',
            'title' => 'Billing',
        ];
        $recorded = $log->recordChange(new EntityChange(
            EntityChangeType::Created,
            'audited_credential',
            $credential,
            [],
            ['id' => 11, ...$values('RECORD', $settings('RECORD'), $expiresAt)],
        ));
        self::assertIsInt($recorded);
        $expected = [
            'accessToken' => '***',
            'clientSecret' => '***',
            'smtpPassword' => '***',
            'webhook_secret' => '***',
            'apiKey' => '***',
            'privateKey' => '***',
            'oauthCredentials' => '***',
            'settings' => '{"smtp":{"host":"mail.example.test","port":587,"password":"***"},"theme":"dark",'
                . '"hooks":[{"url":"https://hooks.example.test/a","signingSecret":"***","tokenTtl":60}]}',
            'payload' => '{"auth":{"refresh_token":"***","expiresIn":3600}}',
            'tokenExpiresAt' => '2026-12-10T08:00:00.000+00:00',
            'tokenCount' => 3,
            'tokenizer' => '***',
            'secretary' => '***',
            'title' => 'Billing',
        ];
        self::assertSame(['attributes' => ['id' => 11, ...$expected]], $this->properties()[$recorded]);

        // The same change as earlier releases wrote it: arrays as JSON text, secrets in clear.
        $legacy = $log->write('default', 'updated', 'audited_credential updated', 'audited_credential', '11', [
            'old' => $values('LEGACY', json_encode($settings('LEGACY'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), '2026-12-10T08:00:00.000+00:00'),
            'attributes' => ['title' => 'Billing', 'oauthCredentials' => '{"refresh":"CRED-LEGACY"}'],
        ], null);

        self::assertSame(['changed' => 1, 'scanned' => 2], $log->scrub());
        $after = $this->properties();
        self::assertSame(['attributes' => ['id' => 11, ...$expected]], $after[$recorded], 'Scrub leaves the entry recorded now as it is.');
        self::assertSame(['old' => $expected, 'attributes' => ['title' => 'Billing', 'oauthCredentials' => '***']], $after[$legacy]);
        self::assertDoesNotMatchRegularExpression(
            '/(ACCESS|CLIENT|SMTP|WEBHOOK|APIKEY|PRIVATE|CRED|NESTED|LIST|TEXT)-(RECORD|LEGACY)/',
            json_encode($after, JSON_THROW_ON_ERROR),
        );
        self::assertSame(['changed' => 0, 'scanned' => 2], $log->scrub(), 'Scrubbing again changes nothing.');
    }

    /**
     * #518: the common credential names outside the first list (key-, session- and
     * header-shaped ones, the Sentry default denylist) are masked when recorded and scrubbed,
     * and JSON text with a byte order mark or invalid UTF-8 is still read, so its secret keys
     * do not slip through in clear. Innocent names next to them stay readable.
     */
    public function testCredentialNamesBeyondTheFirstListAndOddJsonTextAreMasked(): void
    {
        $log = $this->log();
        $credential = new AuditedCredential();
        $credential->id = 14;
        $values = static fn (string $round): array => [
            'signingKey' => "SIGNING-{$round}",
            'encryptionKey' => "ENCKEY-{$round}",
            'hmacKey' => "HMAC-{$round}",
            'awsAccessKey' => "AWS-{$round}",
            'passwd' => "PASSWD-{$round}",
            'dbPwd' => "PWD-{$round}",
            'authorization' => "Bearer AUTHZ-{$round}",
            'sessionId' => "SESSION-{$round}",
            'cookie' => "COOKIE-{$round}",
            'jwt' => "JWT-{$round}",
            'csrf_token' => "CSRF-{$round}",
            'xsrf' => "XSRF-{$round}",
            'smtpDsn' => "smtp://user:DSN-{$round}@mail.example.test:587",
            'bomJson' => "\u{FEFF}{\"password\":\"BOM-{$round}\"}",
            'badUtf8Json' => "{\"note\":\"caf\xE9\",\"password\":\"UTF-{$round}\"}",
            'sessionCount' => 2,
            'author' => 'Ana',
            'primaryKey' => 'id',
            'publicKey' => 'ssh-ed25519 AAAA',
            'oauthProvider' => 'github',
        ];
        $expected = [
            'signingKey' => '***',
            'encryptionKey' => '***',
            'hmacKey' => '***',
            'awsAccessKey' => '***',
            'passwd' => '***',
            'dbPwd' => '***',
            'authorization' => '***',
            'sessionId' => '***',
            'cookie' => '***',
            'jwt' => '***',
            'csrf_token' => '***',
            'xsrf' => '***',
            'smtpDsn' => '***',
            'bomJson' => '{"password":"***"}',
            'badUtf8Json' => '{"note":"caf\ufffd","password":"***"}',
            'sessionCount' => 2,
            'author' => 'Ana',
            'primaryKey' => 'id',
            'publicKey' => 'ssh-ed25519 AAAA',
            'oauthProvider' => 'github',
        ];

        $recorded = $log->recordChange(new EntityChange(
            EntityChangeType::Created,
            'audited_credential',
            $credential,
            [],
            ['id' => 14, ...$values('RECORD')],
        ));
        self::assertIsInt($recorded);
        self::assertSame(['attributes' => ['id' => 14, ...$expected]], $this->properties()[$recorded]);

        $legacy = $log->write('default', 'updated', 'audited_credential updated', 'audited_credential', '14', [
            'old' => $values('LEGACY'),
            'attributes' => ['label' => 'Billing'],
        ], null);
        self::assertSame(['changed' => 1, 'scanned' => 2], $log->scrub());
        $after = $this->properties();
        self::assertSame(['attributes' => ['id' => 14, ...$expected]], $after[$recorded]);
        self::assertSame(['old' => $expected, 'attributes' => ['label' => 'Billing']], $after[$legacy]);
        self::assertDoesNotMatchRegularExpression(
            '/(SIGNING|ENCKEY|HMAC|AWS|PASSWD|PWD|AUTHZ|SESSION|COOKIE|JWT|CSRF|XSRF|DSN|BOM|UTF)-(RECORD|LEGACY)/',
            json_encode($after, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
        );
        self::assertSame(['changed' => 0, 'scanned' => 2], $log->scrub(), 'Scrubbing again changes nothing.');
    }

    /** #518: nesting deeper than masking follows (or than PHP decodes) hides nothing. */
    /**
     * #1180: names of one-time codes, PINs and wallet keys are secret names too, and a field
     * named as a code (`otpCode`, `smsCode`, `walletPin`) masks a number as well, when recorded
     * and when scrubbed, also with an `int` property. Counters and names that only contain the
     * letters (`otpAttempts`, `pinColor`, `footprint`, `shipping`) stay readable.
     */
    #[RequiresMethod(EntityFields::class, 'isSecretCodeName')]
    public function testCodeAndPinNamesAreMaskedEvenAsNumbers(): void
    {
        $log = $this->log();
        $credential = new AuditedCredential();
        $credential->id = 12;
        $values = static fn (string $round, int $code): array => [
            'passcode' => "PASSCODE-{$round}",
            'pinHash' => "PINHASH-{$round}",
            'pin_code' => "PINCODE-{$round}",
            'otpCode' => $code,
            'smsCode' => $code + 1,
            'walletPin' => $code + 2,
            'verificationCode' => "VERIFY-{$round}",
            'emailVerificationCode' => "EMAILVERIFY-{$round}",
            'resetCode' => "RESET-{$round}",
            'twoFactorCode' => "TWOFACTOR-{$round}",
            'privKey' => "PRIVKEY-{$round}",
            'mnemonic' => "MNEMONIC-{$round}",
            'seedPhrase' => "SEED-{$round}",
            'otpHash' => "OTPHASH-{$round}",
            'settings' => ['otp' => $code + 3, 'otpTtl' => 300, 'sms' => ['verification_code' => $code + 4]],
            'otpAttempts' => 2,
            'pinColor' => 'red',
            'footprint' => 'small',
            'shipping' => 'express',
            'title' => 'Login',
        ];
        $recorded = $log->recordChange(new EntityChange(
            EntityChangeType::Created,
            'audited_credential',
            $credential,
            [],
            ['id' => 12, ...$values('RECORD', 811_111)],
        ));
        self::assertIsInt($recorded);
        $expected = [
            'passcode' => '***',
            'pinHash' => '***',
            'pin_code' => '***',
            'otpCode' => '***',
            'smsCode' => '***',
            'walletPin' => '***',
            'verificationCode' => '***',
            'emailVerificationCode' => '***',
            'resetCode' => '***',
            'twoFactorCode' => '***',
            'privKey' => '***',
            'mnemonic' => '***',
            'seedPhrase' => '***',
            'otpHash' => '***',
            'settings' => '{"otp":"***","otpTtl":300,"sms":{"verification_code":"***"}}',
            'otpAttempts' => 2,
            'pinColor' => 'red',
            'footprint' => 'small',
            'shipping' => 'express',
            'title' => 'Login',
        ];
        self::assertSame(['attributes' => ['id' => 12, ...$expected]], $this->properties()[$recorded]);

        // Written by an earlier release: the codes in clear, `otpCode` an `int` property.
        $legacy = $log->write('default', 'updated', 'audited_credential updated', 'audited_credential', '12', [
            'old' => ['settings' => '{"otp":922223,"otpTtl":300,"sms":{"verification_code":922224}}']
                + $values('LEGACY', 922_220),
            'attributes' => ['otpCode' => 922_225, 'otpAttempts' => 3],
        ], null);

        self::assertSame(['changed' => 1, 'scanned' => 2], $log->scrub());
        $after = $this->properties();
        self::assertSame(['attributes' => ['id' => 12, ...$expected]], $after[$recorded], 'Scrub leaves the entry recorded now as it is.');
        self::assertSame(['old' => ['settings' => $expected['settings']] + $expected, 'attributes' => ['otpCode' => '***', 'otpAttempts' => 3]], $after[$legacy]);
        $json = json_encode($after, JSON_THROW_ON_ERROR);
        self::assertDoesNotMatchRegularExpression('/[A-Z]+-(RECORD|LEGACY)/', $json);
        self::assertDoesNotMatchRegularExpression('/8111\d\d|9222\d\d/', $json);
        self::assertSame(['changed' => 0, 'scanned' => 2], $log->scrub(), 'Scrubbing again changes nothing.');
    }

    public function testDeeplyNestedSecretsAreMaskedWhole(): void
    {
        $log = $this->log();
        $credential = new AuditedCredential();
        $credential->id = 12;
        $nested = ['password' => 'DEEP-ARRAY'];
        for ($level = 0; $level < 40; ++$level) {
            $nested = ['level' => $nested];
        }
        $text = str_repeat('[', 600) . '{"password":"DEEP-TEXT"}' . str_repeat(']', 600);
        $recorded = $log->recordChange(new EntityChange(
            EntityChangeType::Created,
            'audited_credential',
            $credential,
            [],
            ['id' => 12, 'settings' => $nested, 'payload' => $text, 'note' => '[not json', 'label' => '{"plain":true}'],
        ));
        self::assertIsInt($recorded);
        $attributes = $this->properties()[$recorded]['attributes'];
        self::assertSame('***', $attributes['payload'], 'JSON deeper than json_decode() reads is masked whole.');
        self::assertStringContainsString('"level":"***"', $attributes['settings']);
        self::assertSame('[not json', $attributes['note']);
        self::assertSame('{"plain":true}', $attributes['label'], 'JSON with no secret keeps its exact text.');
        self::assertDoesNotMatchRegularExpression('/DEEP-(ARRAY|TEXT)/', json_encode($attributes, JSON_THROW_ON_ERROR));
    }

    /** QA #194: an entry the new code records keeps a password* enum, and scrubbing it changes nothing. */
    public function testQaEntriesRecordedNowAreLeftAloneByScrub(): void
    {
        $app = new App(discoverPackages: false);
        $app->container()->instance(ArcanoDatabaseProvider::class, $this->databases);
        $app->container()->instance(ArcanoManager::class, $this->arcano);
        $app->container()->instance(AuditLog::class, $this->log());
        $app->provider(new AuditServiceProvider());
        $app->boot();
        $log = AuditLog::default();
        $this->arcano->observe(new AuditObserver($log));

        $credential = new AuditedCredential();
        $credential->label = 'ada';
        $credential->passwordResetToken = 'RESET-VALUE-1';
        $credential->passwordChangedAt = new \DateTimeImmutable('2026-12-10 05:00:00', new \DateTimeZone('UTC'));
        $credential->passwordStrength = QaStrength::Weak;
        $this->arcano->entityManager()->persist($credential)->run();
        $credential->passwordStrength = QaStrength::Strong;
        $this->arcano->entityManager()->persist($credential)->run();

        [$updated, $created] = $log->forSubject('audited_credential', (string) $credential->id);
        self::assertSame('weakmark', $created->attributes()['passwordStrength'] ?? 'missing', 'enum recorded as it is');
        self::assertSame(['passwordStrength' => 'strongmark'], $updated->attributes());
        $before = $this->properties();
        self::assertSame(['changed' => 0, 'scanned' => 2], $log->scrub(), 'Entries recorded under the current rules need no scrub.');
        self::assertSame($before, $this->properties(), 'Scrub leaves entries recorded under the current rules as they are.');
    }

    public function testListsAcceptPropertyNamesAndSecretsAnySpellingWithoutTheSchema(): void
    {
        // Without Arcano the column name of a field is its snake_case.
        $log = new AuditLog($this->databases, $this->container, clock: fn (): int => $this->now);
        $id = $log->recordChange(
            new EntityChange(EntityChangeType::Created, 'ledger', new \stdClass(), [], [
                'id' => 9,
                'title' => 'Kept',
                'passwordHash' => 'SECRET-VALUE-1',
                'Api_Token' => 'SECRET-VALUE-2',
                'two-factor-secret' => 'SECRET-VALUE-3',
                'internalNotes' => 'NOTES-VALUE',
                'customerEmail' => 'EMAIL-VALUE',
            ]),
            exclude: ['internalNotes'],
            mask: ['customer_email'],
        );
        self::assertIsInt($id);
        self::assertSame(
            ['id' => 9, 'title' => 'Kept', 'customerEmail' => '***'],
            $log->forSubject('ledger', 9)[0]->attributes(),
        );
    }

    /** The secret-name rule is the one nimbus-admin hides by (`EntityFields::isSecretName()`, #524). */
    public function testSecretNamesAreTheNimbusRuleSharedWithTheAdmin(): void
    {
        self::assertSame(EntityFields::SECRET_NAME_PARTS, AuditLog::SECRET_NAME_PARTS);
        $attributes = ['id' => 5, 'title' => 'Kept'];
        $expected = ['id' => 5, 'title' => 'Kept'];
        foreach (EntityFields::SECRET_NAME_PARTS as $part) {
            $attributes['my_' . $part . '_value'] = 'VALUE-' . $part;
            $expected['my_' . $part . '_value'] = AuditLog::MASK;
        }
        $log = new AuditLog($this->databases, $this->container, clock: fn (): int => $this->now);
        $log->recordChange(new EntityChange(EntityChangeType::Created, 'integration', new \stdClass(), [], $attributes));
        self::assertSame($expected, $log->forSubject('integration', 5)[0]->attributes());
    }

    public function testTheFloorIsTheNimbusOneAndCoversTheTwoFactorColumns(): void
    {
        self::assertSame(EntityFields::SECRETS, AuditLog::ALWAYS_EXCLUDED);
        $log = new AuditLog($this->databases, $this->container, clock: fn (): int => $this->now);
        $log->recordChange(new EntityChange(EntityChangeType::Created, 'enrollment', new \stdClass(), [], [
            'id' => 4,
            'subject' => 'user-1',
            'totpSecret' => 'SECRET-VALUE-1',
            'recovery_codes' => 'SECRET-VALUE-2',
        ]));
        self::assertSame(['id' => 4, 'subject' => 'user-1'], $log->forSubject('enrollment', 4)[0]->attributes());
    }

    public function testScrubAppliesTheRulesToEntriesAlreadyRecorded(): void
    {
        $app = new App(discoverPackages: false);
        $app->container()->instance(ArcanoDatabaseProvider::class, $this->databases);
        $app->container()->instance(ArcanoManager::class, $this->arcano);
        $app->container()->instance(AuditLog::class, $this->log());
        $app->provider(new AuditServiceProvider());
        $app->boot();
        $log = AuditLog::default();

        // Entries as 0.8.0 wrote them: keyed by property name, with secrets, excluded and masked fields.
        $legacy = ['id' => 1, 'number' => 'INV-1', 'passwordHash' => 'SECRET-VALUE-1', 'apiToken' => 'SECRET-VALUE-2',
            'twoFactorSecret' => 'SECRET-VALUE-3', 'internalNotes' => 'NOTES-VALUE', 'customerEmail' => 'EMAIL-VALUE'];
        $created = $log->write('default', 'created', 'audited_account created', 'audited_account', '1', ['attributes' => $legacy], null);
        $updated = $log->write('default', 'updated', 'audited_account updated', 'audited_account', '1', [
            'old' => ['number' => 'INV-1', 'rememberToken' => 'SECRET-VALUE-4'],
            'attributes' => ['number' => 'INV-2', 'rememberToken' => 'SECRET-VALUE-5'],
        ], null);
        $other = $log->write('default', 'created', 'invoice created', 'invoice', '7', ['attributes' => ['total' => 10, 'tokenHash' => 'SECRET-VALUE-6']], null);
        $manual = $log->write('billing', 'sent', 'Invoice sent', 'invoice', '7', ['total' => 10, 'currency' => 'BRL'], null);
        // As 0.8.2 wrote it: the values of password* fields other than the secrets.
        $credential = $log->write('default', 'updated', 'audited_credential updated', 'audited_credential', '3', [
            'old' => ['passwordResetToken' => 'RESET-VALUE-1', 'passwordHistory' => '["HISTORY-VALUE-1"]',
                'passwordChangedAt' => '2026-12-10T05:00:00.000+00:00', 'passwordVersion' => 1],
            'attributes' => ['passwordResetToken' => null, 'passwordHistory' => '["HISTORY-VALUE-1","HISTORY-VALUE-2"]',
                'passwordChangedAt' => '2026-12-10T06:00:00.000+00:00', 'passwordVersion' => 2],
        ], null);
        $before = $this->properties();

        $console = new Kernel($app, sys_get_temp_dir());
        self::assertSame(0, $console->call('audit:scrub', ['--dry-run' => true]));
        self::assertSame($before, $this->properties(), 'A dry run writes nothing.');
        self::assertSame(['changed' => 4, 'scanned' => 5], $log->scrub(dryRun: true));

        self::assertSame(0, $console->call('audit:scrub'));
        $after = $this->properties();
        self::assertSame(['attributes' => ['id' => 1, 'number' => 'INV-1', 'customerEmail' => '***']], $after[$created]);
        self::assertSame(['old' => ['number' => 'INV-1'], 'attributes' => ['number' => 'INV-2']], $after[$updated]);
        self::assertSame(['attributes' => ['total' => 10]], $after[$other], 'Secrets go even without an auditable entity.');
        self::assertSame($before[$manual], $after[$manual], 'Custom properties are left alone.');
        self::assertSame([
            'old' => ['passwordResetToken' => '***', 'passwordHistory' => '***',
                'passwordChangedAt' => '2026-12-10T05:00:00.000+00:00', 'passwordVersion' => 1],
            'attributes' => ['passwordResetToken' => null, 'passwordHistory' => '***',
                'passwordChangedAt' => '2026-12-10T06:00:00.000+00:00', 'passwordVersion' => 2],
        ], $after[$credential], 'password* text and lists are masked; a recorded date, a number and null stay.');
        self::assertDoesNotMatchRegularExpression('/(SECRET|NOTES|EMAIL|RESET|HISTORY)-VALUE/', json_encode($after, JSON_THROW_ON_ERROR));
        self::assertSame(['changed' => 0, 'scanned' => 5], $log->scrub(), 'Scrubbing again changes nothing.');
    }

    public function testManualEntryPropertiesMaskSecretNamedKeysAtAnyDepth(): void
    {
        AuditLog::setDefault($log = $this->log());

        $id = activity('auth')->withProperties([
            'input' => ['email' => 'a@b.test', 'password' => 'SECRET-VALUE-1', 'nested' => ['apiToken' => 'SECRET-VALUE-2']],
            'count' => 3,
            'payload' => new PepperPayload('SECRET-VALUE-3'),
            'body' => '{"user":"ada","new_password":"SECRET-VALUE-4"}',
            'clientSecret' => new PepperSecret('SECRET-VALUE-5'),
            'list' => [['token' => 'SECRET-VALUE-6'], ['label' => 'kept']],
        ])->withProperty('tokenExpiresAt', new \DateTimeImmutable('2026-12-19 16:00:00', new \DateTimeZone('UTC')))
            ->withProperty('passwordVersion', 2)
            ->withProperty('passwordChangedAt', '2026-12-10T05:00:00.000+00:00')
            ->event('password-changed')->log('Password changed');

        $properties = $this->properties()[$id];
        self::assertSame([
            'input' => ['email' => 'a@b.test', 'password' => '***', 'nested' => ['apiToken' => '***']],
            'count' => 3,
            'payload' => ['token' => '***'],
            'body' => '{"user":"ada","new_password":"***"}',
            'clientSecret' => '***',
            'list' => [['token' => '***'], ['label' => 'kept']],
            'tokenExpiresAt' => ['date' => '2026-12-19 16:00:00.000000', 'timezone_type' => 3, 'timezone' => 'UTC'],
            'passwordVersion' => 2,
            'passwordChangedAt' => '2026-12-10T05:00:00.000+00:00',
        ], $properties, 'Secret-named keys are masked at any depth, in objects and in JSON text; numbers and dates stay.');
        self::assertDoesNotMatchRegularExpression('/SECRET-VALUE/', json_encode($properties, JSON_THROW_ON_ERROR));
        self::assertSame(['changed' => 0, 'scanned' => 1], $log->scrub(), 'A manual entry recorded now needs no scrub.');

        $plain = activity()->withProperties(['total' => 10, 'meta' => new \stdClass(), 'note' => 'ação'])->log('Plain');
        $text = $this->arcano->database()->select(['properties'])->from('activity_log')->where('id', $plain)->fetchAll()[0]['properties'] ?? null;
        self::assertSame('{"total":10,"meta":{},"note":"ação"}', $text, 'Properties with no secret are written exactly as before.');
    }

    public function testManualPropertiesDeeperThanTheLimitAreMaskedWhole(): void
    {
        AuditLog::setDefault($this->log());
        $deep = 'SECRET-VALUE-1';
        for ($i = 0; $i < 40; ++$i) {
            $deep = ['level' => $deep];
        }

        $id = activity()->withProperties(['deep' => $deep])->log('Deep');

        self::assertDoesNotMatchRegularExpression('/SECRET-VALUE/', json_encode($this->properties()[$id], JSON_THROW_ON_ERROR));
    }

    public function testScrubMasksTheSecretsOfManualEntriesRecordedBefore(): void
    {
        $log = $this->log();
        // As 0.8.6 wrote them: manual properties in clear.
        $manual = $log->write('auth', 'password-changed', 'Password changed', 'user', '1', [
            'input' => ['email' => 'a@b.test', 'password' => 'SECRET-VALUE-1', 'nested' => ['apiToken' => 'SECRET-VALUE-2']],
            'count' => 3,
            'body' => '{"new_password":"SECRET-VALUE-3"}',
            'tokenExpiresAt' => ['date' => '2026-12-19 16:00:00.000000', 'timezone_type' => 3, 'timezone' => 'UTC'],
        ], null);
        // A manual entry with entity-like sections and event: still a manual entry by its description.
        $imported = $log->write('import', 'created', 'Imported from CSV', 'invoice', '7', [
            'attributes' => ['total' => 10, 'sessionId' => 'SECRET-VALUE-4'],
        ], null);
        // An entity change with a key no entity change has: masked by the manual rule.
        $entity = $log->write('default', 'created', 'invoice created', 'invoice', '8', [
            'attributes' => ['total' => 20],
            'context' => ['token' => 'SECRET-VALUE-5'],
        ], null);
        $clean = $log->write('billing', 'sent', 'Invoice sent', 'invoice', '7', ['total' => 10, 'currency' => 'BRL'], null);
        $before = $this->properties();

        self::assertSame(['changed' => 3, 'scanned' => 4], $log->scrub(dryRun: true));
        self::assertSame($before, $this->properties(), 'A dry run writes nothing.');
        self::assertSame(['changed' => 3, 'scanned' => 4], $log->scrub());

        $after = $this->properties();
        self::assertSame([
            'input' => ['email' => 'a@b.test', 'password' => '***', 'nested' => ['apiToken' => '***']],
            'count' => 3,
            'body' => '{"new_password":"***"}',
            'tokenExpiresAt' => ['date' => '2026-12-19 16:00:00.000000', 'timezone_type' => 3, 'timezone' => 'UTC'],
        ], $after[$manual]);
        self::assertSame(['attributes' => ['total' => 10, 'sessionId' => '***']], $after[$imported]);
        self::assertSame(['attributes' => ['total' => 20], 'context' => ['token' => '***']], $after[$entity]);
        self::assertSame($before[$clean], $after[$clean], 'Properties with no secret are left alone.');
        self::assertDoesNotMatchRegularExpression('/SECRET-VALUE/', json_encode($after, JSON_THROW_ON_ERROR));
        self::assertSame(['changed' => 0, 'scanned' => 4], $log->scrub(), 'Scrubbing again changes nothing.');
    }

    /** @return array<int, mixed> The decoded properties of every entry, by id. */
    private function properties(): array
    {
        $properties = [];
        foreach ($this->arcano->database()->select(['id', 'properties'])->from('activity_log')->orderBy('id')->fetchAll() as $row) {
            self::assertIsArray($row);
            self::assertIsString($row['properties']);
            $properties[(int) $row['id']] = json_decode($row['properties'], true, 64, JSON_THROW_ON_ERROR);
        }
        return $properties;
    }

    private function log(bool $recordRequest = false): AuditLog
    {
        return new AuditLog(
            $this->databases,
            $this->container,
            $this->arcano,
            recordIpAddress: $recordRequest,
            recordUserAgent: $recordRequest,
            clock: fn (): int => $this->now,
        );
    }

    /** @return array<int, mixed> */
    private static function role(string $role, string $table): array
    {
        return [
            Schema::ROLE => $role,
            Schema::MAPPER => Mapper::class,
            Schema::DATABASE => 'default',
            Schema::TABLE => $table,
            Schema::PRIMARY_KEY => 'id',
            Schema::COLUMNS => ['id', 'title', 'password_hash', 'internal', 'owner_email'],
            Schema::TYPECAST => ['id' => 'int'],
            Schema::SCHEMA => [],
            Schema::RELATIONS => [],
        ];
    }

    /** @return array<int, mixed> `password*` fields of several types, typecast as Arcano reads them. */
    private static function credentialRole(): array
    {
        return [
            Schema::ROLE => 'audited_credential',
            Schema::MAPPER => Mapper::class,
            Schema::DATABASE => 'default',
            Schema::TABLE => 'audited_credentials',
            Schema::PRIMARY_KEY => 'id',
            Schema::COLUMNS => [
                'id' => 'id',
                'label' => 'label',
                'passwordResetToken' => 'password_reset_token',
                'passwordHistory' => 'password_history',
                'passwordChangedAt' => 'password_changed_at',
                'passwordHash' => 'password_hash',
                'passwordVersion' => 'password_version',
                'passwordStrength' => 'password_strength',
            ],
            Schema::TYPECAST => ['id' => 'int', 'passwordHistory' => 'json', 'passwordChangedAt' => 'datetime', 'passwordVersion' => 'int', 'passwordStrength' => QaStrength::class],
            Schema::SCHEMA => [],
            Schema::RELATIONS => [],
        ];
    }

    /** @return array<int, mixed> camelCase properties over snake_case columns, as `#[Column(name:)]` maps them. */
    private static function accountRole(): array
    {
        return [
            Schema::ROLE => 'audited_account',
            Schema::MAPPER => Mapper::class,
            Schema::DATABASE => 'default',
            Schema::TABLE => 'audited_accounts',
            Schema::PRIMARY_KEY => 'id',
            Schema::COLUMNS => [
                'id' => 'id',
                'number' => 'number',
                'passwordHash' => 'password_hash',
                'rememberToken' => 'remember_token',
                'apiToken' => 'api_token',
                'tokenHash' => 'token_hash',
                'twoFactorSecret' => 'two_factor_secret',
                'twoFactorRecoveryCodes' => 'two_factor_recovery_codes',
                'secret' => 'secret',
                'internalNotes' => 'internal_notes',
                'customerEmail' => 'customer_email',
            ],
            Schema::TYPECAST => ['id' => 'int'],
            Schema::SCHEMA => [],
            Schema::RELATIONS => [],
        ];
    }
}

class AuditedPost
{
    use Auditable;

    public ?int $id = null;

    public string $title = '';

    public string $password_hash = '';

    public string $internal = '';

    public string $owner_email = '';

    public function auditExclude(): array
    {
        return ['internal'];
    }

    public function auditMask(): array
    {
        return ['owner_email'];
    }
}

class AuditedAccount
{
    use Auditable;

    public ?int $id = null;

    public string $number = '';

    public string $passwordHash = '';

    public string $rememberToken = '';

    public string $apiToken = '';

    public string $tokenHash = '';

    public string $twoFactorSecret = '';

    public string $twoFactorRecoveryCodes = '';

    public string $secret = '';

    public string $internalNotes = '';

    public string $customerEmail = '';

    /** Every secret, the excluded notes and the masked e-mail get values marked with `$round`. */
    public function fill(string $round): void
    {
        foreach (['passwordHash', 'rememberToken', 'apiToken', 'tokenHash', 'twoFactorSecret', 'twoFactorRecoveryCodes', 'secret'] as $field) {
            $this->{$field} = "SECRET-VALUE-{$field}-{$round}";
        }
        $this->internalNotes = "NOTES-VALUE-{$round}";
        $this->customerEmail = "EMAIL-VALUE-{$round}@example.test";
    }

    /** Column names, as in the docs. */
    public function auditExclude(): array
    {
        return ['internal_notes'];
    }

    public function auditMask(): array
    {
        return ['customer_email'];
    }
}

class AuditedCredential
{
    use Auditable;

    public ?int $id = null;

    public string $label = '';

    public ?string $passwordResetToken = null;

    /** @var list<string>|null */
    public ?array $passwordHistory = null;

    public ?\DateTimeImmutable $passwordChangedAt = null;

    public string $passwordHash = '';

    public ?int $passwordVersion = null;

    public ?QaStrength $passwordStrength = null;

    public ?PepperSecret $passwordPepper = null;

    public ?PepperPayload $passwordPayload = null;

    public int|PepperSecret|null $passwordCode = null;

    public ?StringableDate $passwordRotatedAt = null;

    public (\DateTimeInterface&\Stringable)|null $passwordExpiresAt = null;

    public ?int $otpCode = null;

    public ?int $otpAttempts = null;
}

final class PepperSecret implements \Stringable
{
    public function __construct(private string $value)
    {
    }

    public function __toString(): string
    {
        return $this->value;
    }
}

final class PepperPayload implements \JsonSerializable
{
    public function __construct(private string $token)
    {
    }

    /** @return array{token: string} */
    public function jsonSerialize(): array
    {
        return ['token' => $this->token];
    }
}

final class StringableDate extends \DateTimeImmutable implements \Stringable
{
    public function __toString(): string
    {
        return $this->format('Y-m-d H:i:s');
    }
}

enum QaStrength: string
{
    case Weak = 'weakmark';
    case Strong = 'strongmark';
}

class PlainNote
{
    public ?int $id = null;

    public string $title = '';

    public string $password_hash = '';

    public string $internal = '';

    public string $owner_email = '';
}
