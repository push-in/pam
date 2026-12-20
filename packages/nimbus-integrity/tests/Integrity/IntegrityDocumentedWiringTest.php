<?php

declare(strict_types=1);

namespace Nimbus\Tests\Integrity;

use AppAttest\AppId;
use AppAttest\CategoryPolicy;
use AppAttest\Environment;
use AppAttest\Testing\TestAuthority;
use AppAttest\ValidationCategory;
use AppAttest\Verifier;
use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\TokenPrincipal;
use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Repository;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Http\Client\Factory;
use Nimbus\Http\Client\Http;
use Nimbus\Integrity\AppAttestVerifier;
use Nimbus\Integrity\ContainerRequireIntegrity;
use Nimbus\Integrity\DatabaseAppAttestKeyStore;
use Nimbus\Integrity\GoogleAccessTokens;
use Nimbus\Integrity\IntegrityNonces;
use Nimbus\Integrity\IntegrityServiceProvider;
use Nimbus\Integrity\PlayIntegrityVerifier;
use Nimbus\Integrity\ServiceAccount;
use Nimbus\RouteRegistrar;
use Nimbus\Testing\TestClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Runs the routes block of the README as written in an application with the discovered
 * provider: a nonce, an App Attest enrollment, and protected requests from both platforms. A
 * change to the README or to the code that breaks the other fails here.
 */
#[CoversClass(IntegrityServiceProvider::class)]
#[CoversClass(ContainerRequireIntegrity::class)]
final class IntegrityDocumentedWiringTest extends TestCase
{
    private const array ENVIRONMENT = [
        'PLAY_INTEGRITY_PACKAGE',
        'GOOGLE_APPLICATION_CREDENTIALS',
        'APP_ATTEST_APP_ID',
        'APP_ATTEST_ENVIRONMENT',
        'INTEGRITY_NONCE_TTL',
    ];

    private IntegrityTestDatabase $database;

    /** @var array<string, string|false> */
    private array $saved = [];

    private string $signedHash = '';

    protected function setUp(): void
    {
        $this->database = IntegrityTestDatabase::create();
        foreach (self::ENVIRONMENT as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        $this->database->drop();
    }

    public function testTheReadmeRoutesProtectRequestsFromBothPlatforms(): void
    {
        $appId = new AppId('ABCDE12345', 'com.example.pam');
        $authority = TestAuthority::create();
        $logger = new MemoryLogger();
        $app = $this->application();
        // What the provider would bind from .env, with a test root and a fake Google.
        $app->container()->instance(AppAttestVerifier::class, new AppAttestVerifier(
            new Verifier($appId, Environment::Production, CategoryPolicy::only(ValidationCategory::AppStore), $authority->rootPem()),
            new DatabaseAppAttestKeyStore($this->database->databases),
        ));
        $app->container()->instance(PlayIntegrityVerifier::class, $this->play());
        $app->container()->instance(LoggerInterface::class, $logger);

        $router = new RouteRegistrar($app);
        eval(self::block('// routes.php'));
        $app->boot();
        $client = new TestClient($app);

        // iOS: enroll the key with a challenge from the challenge route, then sign a payment.
        $device = $authority->device($appId, Environment::Production, ValidationCategory::AppStore);
        $challenge = $client->postJson('/integrity/app-attest/challenge')->assertOk()->json('challenge');
        self::assertIsString($challenge);
        $keyId = base64_encode($device->keyId);
        $enrollment = [
            'keyId' => $keyId,
            'attestation' => base64_encode($device->attest(hash('sha256', $challenge, true))),
            'challenge' => $challenge,
        ];
        $client->postJson('/integrity/app-attest', $enrollment)->assertCreated()->assertJsonPath('attested', true);
        $client->postJson('/integrity/app-attest', $enrollment)->assertUnauthorized();

        $body = $this->paymentBody($client);
        $headers = ['x-app-attest-key-id' => $keyId, 'x-app-attest-assertion' => base64_encode($device->assert($body))];
        $client->request('POST', '/payments', [], $headers, $body)->assertOk()->assertJsonPath('paid', true);
        $client->request('POST', '/payments', [], $headers, $body)->assertUnauthorized();

        // Android: a token for the body's hash.
        $body = $this->paymentBody($client);
        $this->signedHash = base64_encode(hash('sha256', $body, true));
        $client->request('POST', '/payments', [], ['x-integrity-token' => PlayIntegrityVerifierTest::TOKEN], $body)
            ->assertOk();
        // A token for a body whose amount changed on the way.
        $body = $this->paymentBody($client);
        $this->signedHash = base64_encode(hash('sha256', $body, true));
        $client->request('POST', '/payments', [], ['x-integrity-token' => PlayIntegrityVerifierTest::TOKEN], str_replace('1500', '9999', $body))
            ->assertUnauthorized()->assertDontSee('request_hash_mismatch');
        $client->postJson('/payments', ['amount' => 1500])->assertUnauthorized();

        self::assertSame(['invalid_nonce', 'request_hash_mismatch', 'missing_proof'], array_map(
            static fn (array $record): mixed => $record['context']['reason'] ?? null,
            $logger->records,
        ));

        // The routes that hand out nonces are throttled: free nonces would fill the store and
        // spend Google's quota. Three nonces were issued above; the limit is 10 a minute.
        for ($issued = 3; $issued < 10; $issued++) {
            $client->postJson('/integrity/nonce')->assertOk();
        }
        $refused = $client->postJson('/integrity/nonce')->assertStatus(429);
        self::assertNotNull($refused->header('retry-after'));
        for ($issued = 1; $issued < 5; $issued++) {
            $client->postJson('/integrity/app-attest/challenge')->assertOk();
        }
        $client->postJson('/integrity/app-attest/challenge')->assertStatus(429);
        for ($attempt = 2; $attempt < 5; $attempt++) {
            $client->postJson('/integrity/app-attest', $enrollment)->assertUnauthorized();
        }
        $client->postJson('/integrity/app-attest', $enrollment)->assertStatus(429);
    }

    public function testTheReadmeRoutesBehindLoginBindTheNonceToTheUser(): void
    {
        $app = $this->application();
        $app->container()->instance(PlayIntegrityVerifier::class, $this->play());
        $router = new RouteRegistrar($app);
        eval(self::block('// Behind login'));
        // The application's Authenticator, here one that knows no one.
        $app->container()->instance(Authenticator::class, new class implements Authenticator {
            public function authenticate(\Pam\Http\Request $request): ?\Nimbus\Auth\Principal
            {
                return null;
            }
        });
        $app->boot();
        $client = new TestClient($app);

        $client->postJson('/integrity/nonce')->assertUnauthorized();

        $client->actingAs(new TokenPrincipal('user-1', ['*'], 'token-1'));
        $body = $this->paymentBody($client);
        $this->signedHash = base64_encode(hash('sha256', $body, true));
        $headers = ['x-integrity-token' => PlayIntegrityVerifierTest::TOKEN];

        // Another user with the same body, nonce and token: refused, and the nonce is not spent.
        $client->actingAs(new TokenPrincipal('user-2', ['*'], 'token-2'));
        $client->request('POST', '/payments', [], $headers, $body)->assertUnauthorized();
        $client->actingAs(new TokenPrincipal('user-1', ['*'], 'token-1'));
        $client->request('POST', '/payments', [], $headers, $body)->assertOk()->assertJsonPath('paid', true);
        $client->request('POST', '/payments', [], $headers, $body)->assertUnauthorized();

        // The throttle counts per user: user-1 used 1 of 10, user-2 has its own 10.
        for ($issued = 1; $issued < 10; $issued++) {
            $client->postJson('/integrity/nonce')->assertOk();
        }
        $client->postJson('/integrity/nonce')->assertStatus(429);
        $client->actingAs(new TokenPrincipal('user-2', ['*'], 'token-2'));
        $client->postJson('/integrity/nonce')->assertOk();
    }

    public function testTheProviderBindsWhatTheEnvironmentConfigures(): void
    {
        $app = $this->application();
        $app->boot();
        self::assertInstanceOf(IntegrityNonces::class, $app->container()->get(IntegrityNonces::class));
        self::assertFalse($app->container()->has(PlayIntegrityVerifier::class));
        self::assertFalse($app->container()->has(AppAttestVerifier::class));

        $credentials = tempnam(sys_get_temp_dir(), 'play-integrity-');
        self::assertIsString($credentials);
        file_put_contents($credentials, PlayIntegrityVerifierTest::serviceAccountJson());
        putenv('PLAY_INTEGRITY_PACKAGE=com.example.pam');
        putenv("GOOGLE_APPLICATION_CREDENTIALS={$credentials}");
        putenv('APP_ATTEST_APP_ID=ABCDE12345.com.example.pam');
        try {
            $app = $this->application();
            $app->boot();
        } finally {
            unlink($credentials);
        }
        self::assertInstanceOf(PlayIntegrityVerifier::class, $app->container()->get(PlayIntegrityVerifier::class));
        self::assertInstanceOf(AppAttestVerifier::class, $app->container()->get(AppAttestVerifier::class));
    }

    public function testTheMiddlewareSaysWhatIsMissing(): void
    {
        $app = $this->application();
        $app->post('/payments', static fn (): array => ['paid' => true])->middleware('integrity:payment');
        $errors = [];
        $app->onError(static function (\Throwable $error, \Pam\Http\Response $response) use (&$errors): \Pam\Http\Response {
            $errors[] = $error->getMessage();
            return $response->status(500);
        });
        $app->boot();

        // No verifier configured: the route fails loudly instead of letting requests through.
        $response = (new TestClient($app))->postJson('/payments', ['nonce' => 'x']);
        self::assertSame(500, $response->status());
        self::assertCount(1, $errors);
        self::assertStringStartsWith('The integrity middleware has no verifier', $errors[0]);

        $this->expectException(\InvalidArgumentException::class);
        $this->application()->post('/orders', static fn (): array => [])->middleware('integrity');
    }

    private function application(): App
    {
        $app = new App(discoverPackages: false);
        // What ArcanoServiceProvider binds, an application cache, and the discovered provider.
        $app->container()->instance(ArcanoDatabaseProvider::class, $this->database->databases);
        $app->container()->instance(Repository::class, new Repository(new MemoryStore()));
        $app->provider(new IntegrityServiceProvider());
        return $app;
    }

    private function paymentBody(TestClient $client): string
    {
        $nonce = $client->postJson('/integrity/nonce')->assertOk()->json('nonce');
        self::assertIsString($nonce);
        return json_encode(['amount' => 1500, 'nonce' => $nonce], JSON_THROW_ON_ERROR);
    }

    private function play(): PlayIntegrityVerifier
    {
        $http = new Factory();
        $http->fake([
            'oauth2.googleapis.com/token' => ['access_token' => 'ya29.test', 'expires_in' => 3599],
            'playintegrity.googleapis.com/*' => fn (): \Nimbus\Http\Client\Response => Http::response(
                PlayIntegrityVerifierTest::verdict($this->signedHash, time() * 1000),
            ),
        ])->preventStrayRequests();
        $tokens = new GoogleAccessTokens(ServiceAccount::fromJson(PlayIntegrityVerifierTest::serviceAccountJson()), $http);
        return new PlayIntegrityVerifier(PlayIntegrityVerifierTest::PACKAGE, $tokens, $http);
    }

    /** The README's PHP code block that starts with $marker, without the fence and the imports. */
    private static function block(string $marker): string
    {
        $markdown = file_get_contents(dirname(__DIR__, 2) . '/README.md');
        self::assertIsString($markdown);
        preg_match_all('/^```php\n(.*?)^```$/ms', $markdown, $matches);
        $blocks = array_values(array_filter($matches[1], static fn (string $code): bool => str_starts_with($code, $marker)));
        self::assertCount(1, $blocks, "One PHP block starting with {$marker} in the README.");
        // eval() runs in this namespace: the README's imports become fully qualified names.
        preg_match_all('/^use ([^;]+);$/m', $blocks[0], $imports);
        $code = preg_replace('/^use [^;]+;$/m', '', $blocks[0]) ?? '';
        foreach ($imports[1] as $class) {
            $short = substr((string) strrchr('\\' . $class, '\\'), 1);
            $code = preg_replace('/(?<![\\\\\w])' . $short . '\b/', '\\' . $class, $code) ?? $code;
        }
        return $code;
    }
}
