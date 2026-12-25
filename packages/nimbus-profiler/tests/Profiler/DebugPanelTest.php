<?php

declare(strict_types=1);

namespace Nimbus\Tests\Profiler;

use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\Principal;
use Nimbus\Database\EntityFields;
use Nimbus\Http\Client\Factory;
use Nimbus\Http\Client\Http;
use Nimbus\Http\Client\HttpFake;
use Nimbus\Jobs\InvokableJobHandler;
use Nimbus\Jobs\JobOutcome;
use Nimbus\Jobs\QueueFake;
use Nimbus\Mail\MailFake;
use Nimbus\Mail\Mailer;
use Nimbus\Notifications\Mail\MailMessage;
use Nimbus\Profiler\DebugEntry;
use Nimbus\Profiler\DebugEntryType;
use Nimbus\Profiler\DebugPanel;
use Nimbus\Profiler\DebugPanelMiddleware;
use Nimbus\Profiler\DebugRecorder;
use Nimbus\Profiler\RecordingHttpTransport;
use Nimbus\Profiler\RecordingJobDispatcher;
use Nimbus\Profiler\RecordingJobHandler;
use Nimbus\Profiler\RecordingMailTransport;
use Nimbus\Testing\TestClient;
use Nimbus\Tests\Broadcasting\HeaderAuthenticator;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;

#[CoversClass(DebugPanel::class)]
#[CoversClass(DebugPanelMiddleware::class)]
#[CoversClass(DebugRecorder::class)]
#[CoversClass(DebugEntry::class)]
#[CoversClass(DebugEntryType::class)]
#[CoversClass(RecordingJobDispatcher::class)]
#[CoversClass(RecordingJobHandler::class)]
#[CoversClass(RecordingMailTransport::class)]
#[CoversClass(RecordingHttpTransport::class)]
final class DebugPanelTest extends TestCase
{
    protected function tearDown(): void
    {
        Http::swap(null);
    }

    public function testItIsDisabledOutsideDevelopment(): void
    {
        self::assertFalse(DebugPanel::enabledByDefault([]));
        self::assertFalse(DebugPanel::enabledByDefault(['APP_ENV' => 'production']));
        self::assertFalse(DebugPanel::enabledByDefault(['APP_ENV' => 'local', 'APP_DEBUG' => 'false']));
        self::assertTrue(DebugPanel::enabledByDefault(['PAM_ENV' => 'development']));
        self::assertNull(DebugPanel::register(new App(discoverPackages: false), enabled: false));
    }

    public function testItRecordsRequestsExceptionsJobsMailsAndHttpCalls(): void
    {
        $app = new App(discoverPackages: false);
        $panel = DebugPanel::register($app, enabled: true);
        self::assertInstanceOf(DebugPanel::class, $panel);
        $app->container()->instance(Authenticator::class, new HeaderAuthenticator());
        $app->gate()->define('viewDebugPanel', static fn (Principal $user): bool => $user->identifier() === 'dev');
        $jobs = $panel->jobs(new QueueFake());
        $mail = new MailFake();
        $mailer = new Mailer($panel->mailTransport($mail), 'app@example.test');
        $http = new HttpFake(['*' => ['ok' => true]]);
        Http::swap(new Factory($http));
        $panel->recordHttpFacade();
        $app->post('/orders', static function (Response $response) use ($jobs, $mailer): Response {
            $jobs->dispatch(new \ArrayObject(), 2, 5);
            $mailer->to('ana@example.test')->send(MailMessage::make()->subject('Hi')->line('Body'));
            Http::get('https://api.example.test/sync?token=abc&x=1');
            return $response->json(['ok' => true], 201);
        });
        $app->get('/boom', static fn (): never => throw new \RuntimeException('Exploded'));
        $client = new TestClient($app->boot());

        $client->postJson('/orders', ['password' => 'hunter2', 'name' => 'x'], ['authorization' => 'Bearer s'])->assertStatus(201);
        $client->get('/boom')->assertStatus(500);

        $recorder = $panel->recorder();
        [$boom, $orders] = $recorder->entries(DebugEntryType::Request);
        self::assertSame('/orders', $orders->data['path']);
        self::assertSame(201, $orders->data['status']);
        self::assertSame(['password' => '********', 'name' => 'x'], $orders->data['body']);
        self::assertIsArray($orders->data['headers']);
        self::assertSame('********', $orders->data['headers']['authorization']);
        self::assertSame(\RuntimeException::class, $boom->data['exception']);
        [$exception] = $recorder->entries(DebugEntryType::Exception);
        self::assertSame('Exploded', $exception->data['message']);
        self::assertSame($boom->requestToken, $exception->requestToken);
        $related = $recorder->entries(null, $orders->requestToken);
        self::assertSame(['request', 'http', 'mail', 'job'], array_map(static fn (DebugEntry $entry): string => $entry->type->value, $related));
        [$call] = $recorder->entries(DebugEntryType::Http);
        self::assertSame('https://api.example.test/sync?token=********&x=1', $call->data['url']);
        self::assertSame(['ana@example.test'], $recorder->entries(DebugEntryType::Mail)[0]->data['to']);
        self::assertSame(['Hi'], array_map(static fn ($email) => $email->getSubject(), $mail->sent()));

        $client->getJson('/_debug/entries')->assertStatus(401);
        $client->getJson('/_debug/entries', ['x-user' => 'someone'])->assertStatus(403);
        $dev = ['x-user' => 'dev'];
        $list = $client->getJson('/_debug/entries?type=request', $dev)->assertOk();
        $list->assertJsonCount(2, 'data');
        $client->getJson('/_debug/entries/' . $orders->id, $dev)->assertOk()->assertJsonCount(3, 'data.related');
        $client->getJson('/_debug/entries/missing', $dev)->assertStatus(404);
        $page = $client->get('/_debug', $dev)->assertOk();
        self::assertStringContainsString('Nimbus debug panel', $page->body());
        self::assertCount(2, $recorder->entries(DebugEntryType::Request), 'Panel requests are not recorded.');
    }

    /**
     * Two-factor recovery codes, the secrets of EntityFields and the fields of urlencoded forms
     * are masked; response bodies are not recorded at all.
     */
    public function testExceptionTracesLeaveOutCallArguments(): void
    {
        // The PAM runtime defaults: arguments kept, strings up to 15 bytes.
        $previous = ['zend.exception_ignore_args' => ini_set('zend.exception_ignore_args', '0'),
            'zend.exception_string_param_max_len' => ini_set('zend.exception_string_param_max_len', '15')];
        try {
            $error = (static function (string $password): \RuntimeException {
                return new \RuntimeException('Login failed');
            })('hunter2-secret');
            self::assertStringContainsString('hunter2', $error->getTraceAsString(), 'The runtime must keep arguments for this test to mean anything.');

            $recorder = new DebugRecorder();
            $recorder->exception($error);
            [$entry] = $recorder->entries(DebugEntryType::Exception);
            $trace = $entry->data['trace'];
        } finally {
            foreach ($previous as $name => $value) {
                ini_set($name, (string) $value);
            }
        }

        self::assertIsArray($trace);
        self::assertStringNotContainsString('hunter2', implode("\n", $trace));
        self::assertMatchesRegularExpression('/^#0 .+\(\d+\): .*\{closure.*\}\(\)$/', $trace[0]);
        self::assertSame('#' . (count($trace) - 1) . ' {main}', $trace[count($trace) - 1]);
    }

    public function testRecoveryCodesAndFormFieldsAreMasked(): void
    {
        $app = new App(discoverPackages: false);
        $panel = DebugPanel::register($app, enabled: true);
        self::assertInstanceOf(DebugPanel::class, $panel);
        $app->container()->instance(Authenticator::class, new HeaderAuthenticator());
        $app->gate()->define('viewDebugPanel', static fn (Principal $user): bool => $user->identifier() === 'dev');
        $app->post('/two-factor/challenge', static fn (Response $response): Response => $response->json(['ok' => true]));
        $app->post('/two-factor/recovery-codes', static fn (Response $response): Response => $response->json(['recovery_codes' => ['RESPONSE-CODE-1', 'RESPONSE-CODE-2']]));
        $app->post('/login', static fn (Response $response): Response => $response->json(['ok' => true]));
        $client = new TestClient($app->boot());

        $client->postJson('/two-factor/challenge?recovery_code=QUERY-CODE', [
            'recovery_code' => 'REQUEST-CODE',
            'email' => 'ana@example.test',
            'profile' => ['two_factor_recovery_codes' => ['NESTED-CODE'], 'totp_secret' => 'TOTP-SECRET'],
        ])->assertOk();
        $client->postJson('/two-factor/recovery-codes')->assertOk()->assertJsonCount(2, 'recovery_codes');
        $client->post('/login', ['email' => 'ana@example.test', 'password' => 'FORM-PASSWORD', '_token' => 'FORM-TOKEN', 'remember' => '1'])->assertOk();
        $client->request('POST', '/login', headers: ['content-type' => 'Application/X-WWW-Form-Urlencoded; charset=UTF-8'], body: 'recovery-code=FORM-CODE&email=ana%40example.test')->assertOk();

        $dev = ['x-user' => 'dev'];
        $listed = $client->getJson('/_debug/entries?type=request', $dev)->assertOk()->body();
        $ids = array_map(static fn (DebugEntry $entry): string => $entry->id, $panel->recorder()->entries(DebugEntryType::Request));
        self::assertCount(4, $ids);
        $shown = $listed . implode('', array_map(static fn (string $id): string => $client->getJson('/_debug/entries/' . $id, $dev)->assertOk()->body(), $ids));
        self::assertDoesNotMatchRegularExpression('/(QUERY|REQUEST|NESTED|RESPONSE|FORM)-(CODE|PASSWORD|TOKEN)|TOTP-SECRET/', $shown);

        [$formCode, $form, , $challenge] = $panel->recorder()->entries(DebugEntryType::Request);
        self::assertSame(['recovery_code' => '********'], $challenge->data['query']);
        self::assertSame([
            'recovery_code' => '********',
            'email' => 'ana@example.test',
            'profile' => ['two_factor_recovery_codes' => '********', 'totp_secret' => '********'],
        ], $challenge->data['body']);
        self::assertSame(['email' => 'ana@example.test', 'password' => '********', '_token' => '********', 'remember' => '1'], $form->data['body']);
        self::assertSame(['recovery-code' => '********', 'email' => 'ana@example.test'], $formCode->data['body']);
    }

    /**
     * The secret names of the admin panel and of the audit log (EntityFields::isSecretName())
     * are masked too, at the top of a body, nested and in the query: key material, seed
     * phrases, PINs and one-time, backup and verification codes.
     */
    #[RequiresMethod(EntityFields::class, 'isSecretCodeName')]
    public function testTheSecretNamesOfTheAdminAndTheAuditLogAreMasked(): void
    {
        $names = [
            'otpCode', 'otp', 'pin', 'pinHash', 'pin_code', 'verificationCode', 'resetCode', 'mfaCode', 'totp',
            'backupCodes', 'twoFactorCode', 'privateKey', 'private_key', 'seedPhrase', 'mnemonic', 'cvc',
        ];
        $values = [];
        foreach ($names as $index => $name) {
            $values[$name] = 'LEAK-' . $index;
        }
        $values['backupCodes'] = ['LEAK-ARRAY-1', 'LEAK-ARRAY-2'];
        $values['pin'] = 4321;
        [$client, $panel] = $this->loginPanel();

        $client->postJson('/login?seedPhrase=LEAK-QUERY&email=ana%40example.test', $values + ['email' => 'ana@example.test', 'wallet' => $values])->assertOk();

        $listed = $client->getJson('/_debug/entries?type=request', ['x-user' => 'dev'])->assertOk()->body();
        self::assertStringNotContainsString('LEAK', $listed);
        self::assertStringNotContainsString('4321', $listed);
        [$login] = $panel->recorder()->entries(DebugEntryType::Request);
        $masked = array_fill_keys($names, '********');
        self::assertSame(['seedPhrase' => '********', 'email' => 'ana@example.test'], $login->data['query']);
        self::assertSame($masked + ['email' => 'ana@example.test', 'wallet' => $masked], $login->data['body']);
    }

    /** Names that only look like a secret stay readable, with any core: `code` alone is no credential. */
    public function testFieldsThatAreNoSecretStayReadable(): void
    {
        $fields = [
            'email' => 'ana@example.test', 'postcode' => '01000-000', 'country_code' => 'BR', 'code' => 'ORDER-7',
            'zip' => '90210', 'pinColor' => 'red', 'shipping' => 'express', 'opinion' => 'fine',
        ];
        [$client, $panel] = $this->loginPanel();

        $client->postJson('/login', $fields)->assertOk();

        [$login] = $panel->recorder()->entries(DebugEntryType::Request);
        self::assertSame($fields, $login->data['body']);
    }

    /** @return array{TestClient, DebugPanel} */
    private function loginPanel(): array
    {
        $app = new App(discoverPackages: false);
        $panel = DebugPanel::register($app, enabled: true);
        self::assertInstanceOf(DebugPanel::class, $panel);
        $app->container()->instance(Authenticator::class, new HeaderAuthenticator());
        $app->gate()->define('viewDebugPanel', static fn (Principal $user): bool => $user->identifier() === 'dev');
        $app->post('/login', static fn (Response $response): Response => $response->json(['ok' => true]));
        return [new TestClient($app->boot()), $panel];
    }

    /**
     * A multipart form (an upload next to a password) is recorded as masked fields and file
     * metadata, never the raw parts; a form past max_input_vars does not warn; long values are cut.
     */
    public function testMultipartFormsAreMaskedAndLargeFormsBounded(): void
    {
        $app = new App(discoverPackages: false);
        $panel = DebugPanel::register($app, enabled: true);
        self::assertInstanceOf(DebugPanel::class, $panel);
        $app->post('/register', static fn (Response $response): Response => $response->json(['ok' => true]));
        $client = new TestClient($app->boot());

        $part = static fn (string $name, string $value): string => "--XQA\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        $multipart = $part('email', 'ana@example.test')
            . $part('password', 'MULTI-PASSWORD')
            . $part('_token', 'MULTI-TOKEN')
            . $part('recovery_code', 'MULTI-CODE')
            . $part('user[password]', 'NESTED-PASSWORD')
            . $part('note', "two\r\nlines & [brackets] %5B")
            . "--XQA\r\nContent-Disposition: form-data; name=\"avatar\"; filename=\"me.png\"\r\nContent-Type: image/png\r\n\r\nFILE-CONTENT-BYTES\r\n"
            . "--XQA--\r\n";
        $client->request('POST', '/register', headers: ['content-type' => 'multipart/form-data; boundary=XQA'], body: $multipart)->assertOk();
        $client->request('POST', '/register', headers: ['content-type' => 'multipart/form-data'], body: $multipart)->assertOk();

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            $fields = [];
            for ($index = 0; $index < 1500; $index++) {
                $fields[] = "field{$index}=v";
            }
            $client->request('POST', '/register', headers: ['content-type' => 'application/x-www-form-urlencoded'], body: implode('&', $fields))->assertOk();
        } finally {
            restore_error_handler();
        }
        $client->postJson('/register', ['bio' => str_repeat('b', 200_000), 'password' => 'JSON-PASSWORD'])->assertOk();

        [$long, $large, $noBoundary, $upload] = $panel->recorder()->entries(DebugEntryType::Request);
        self::assertSame([
            'email' => 'ana@example.test',
            'password' => '********',
            '_token' => '********',
            'recovery_code' => '********',
            'user' => ['password' => '********'],
            'note' => "two\r\nlines & [brackets] %5B",
            'avatar' => ['file' => 'me.png', 'type' => 'image/png', 'size' => 18],
        ], $upload->data['body']);
        self::assertSame('[multipart body without a boundary, not recorded]', $noBoundary->data['body']);
        $recorded = (string) json_encode(array_map(static fn (DebugEntry $entry): array => $entry->data, $panel->recorder()->entries()));
        self::assertDoesNotMatchRegularExpression('/MULTI-|NESTED-PASSWORD|FILE-CONTENT|JSON-PASSWORD/', $recorded);

        self::assertSame([], $warnings);
        $largeBody = $large->data['body'];
        self::assertIsArray($largeBody);
        self::assertCount(1001, $largeBody);
        self::assertSame('v', $largeBody['field999']);
        self::assertSame('500 more fields not recorded', $largeBody['…']);

        $longBody = $long->data['body'];
        self::assertIsArray($longBody);
        self::assertSame(str_repeat('b', 4_096) . '...', $longBody['bio']);
        self::assertSame('********', $longBody['password']);
    }

    /**
     * PAM's server streams a multipart body to disk: the request has no raw body, and its
     * fields and files are this request's $_POST and $_FILES. They are recorded as a buffered
     * multipart body is, masked, files as metadata (card push-in/pam-team#535).
     */
    public function testAStreamedMultipartFormIsRecordedFromTheRuntimeFields(): void
    {
        $app = new App(discoverPackages: false);
        $panel = DebugPanel::register($app, enabled: true);
        self::assertInstanceOf(DebugPanel::class, $panel);
        $app->post('/register', static fn (Response $response): Response => $response->json(['ok' => true]));
        $client = new TestClient($app->boot());
        [$post, $files] = [$_POST, $_FILES];
        $_POST = ['email' => 'ana@example.test', 'password' => 'STREAMED-PASSWORD', 'user' => ['password' => 'NESTED-PASSWORD']];
        $_FILES = [
            'avatar' => ['name' => 'me.png', 'full_path' => 'me.png', 'type' => 'image/png', 'tmp_name' => '/tmp/phpA', 'error' => 0, 'size' => 18],
            'photos' => [
                'name' => ['a.jpg', 'b.jpg'],
                'type' => ['image/jpeg', ''],
                'tmp_name' => ['/tmp/phpB', '/tmp/phpC'],
                'error' => [0, 0],
                'size' => [10, 20],
            ],
        ];
        try {
            $client->request('POST', '/register', headers: ['content-type' => 'multipart/form-data; boundary=XQA'], body: '')->assertOk();
            $_POST = ['email' => 'not-this-request@example.test'];
            $buffered = "--XQA\r\nContent-Disposition: form-data; name=\"email\"\r\n\r\nbody@example.test\r\n--XQA--\r\n";
            $client->request('POST', '/register', headers: ['content-type' => 'multipart/form-data; boundary=XQA'], body: $buffered)->assertOk();
            $client->request('POST', '/register', headers: ['content-type' => 'application/x-www-form-urlencoded'], body: '')->assertOk();
        } finally {
            [$_POST, $_FILES] = [$post, $files];
        }

        [$empty, $withBody, $streamed] = $panel->recorder()->entries(DebugEntryType::Request);
        self::assertSame([
            'email' => 'ana@example.test',
            'password' => '********',
            'user' => ['password' => '********'],
            'avatar' => ['file' => 'me.png', 'type' => 'image/png', 'size' => 18],
            'photos' => [
                ['file' => 'a.jpg', 'type' => 'image/jpeg', 'size' => 10],
                ['file' => 'b.jpg', 'type' => null, 'size' => 20],
            ],
        ], $streamed->data['body']);
        self::assertSame(['email' => 'body@example.test'], $withBody->data['body']);
        self::assertNull($empty->data['body']);
        $recorded = (string) json_encode(array_map(static fn (DebugEntry $entry): array => $entry->data, $panel->recorder()->entries()));
        self::assertDoesNotMatchRegularExpression('/STREAMED-PASSWORD|NESTED-PASSWORD|\/tmp\/php/', $recorded);
    }

    public function testTheJobHandlerRecordsRunsAndFailures(): void
    {
        $recorder = new DebugRecorder();
        $handler = new RecordingJobHandler(new InvokableJobHandler(), $recorder);

        self::assertSame(JobOutcome::Complete, $handler->handle(new class {
            public function handle(): void
            {
            }
        }));
        try {
            $handler->handle(new class {
                public function handle(): never
                {
                    throw new \DomainException('bad job');
                }
            });
        } catch (\DomainException) {
        }

        $jobs = $recorder->entries(DebugEntryType::Job);
        self::assertSame(['failed', 'processed'], array_map(static fn (DebugEntry $entry): mixed => $entry->data['event'], $jobs));
        self::assertCount(1, $recorder->entries(DebugEntryType::Exception));
        $recorder->clear();
        self::assertSame([], $recorder->entries());
    }

    public function testCapacityIsBounded(): void
    {
        $recorder = new DebugRecorder(3);
        for ($index = 0; $index < 5; ++$index) {
            $recorder->query('select ' . $index, 1.0);
        }
        self::assertSame(['select 4', 'select 3', 'select 2'], array_map(
            static fn (DebugEntry $entry): mixed => $entry->data['sql'],
            $recorder->entries(),
        ));
        self::assertNull($recorder->find('nope'));
        $this->expectException(\InvalidArgumentException::class);
        new DebugRecorder(0);
    }
}
