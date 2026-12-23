<?php

declare(strict_types=1);

namespace Nimbus\Tests\TwoFactor;

use Nimbus\App;
use Nimbus\Auth\HmacTokenCodec;
use Nimbus\Auth\LoginTokenIssuer;
use Nimbus\Auth\RefreshTokens;
use Nimbus\Auth\TokenPairIssuer;
use Nimbus\Auth\TokenPrincipal;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Runtime\SharedTables;
use Nimbus\Testing\TestClient;
use Nimbus\TwoFactor\TwoFactorAppProvider;
use Nimbus\TwoFactor\TwoFactorLogin;
use Nimbus\TwoFactor\TwoFactorServiceProvider;
use OTPHP\TOTP;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the wiring code of docs/nimbus/dois-fatores.md and of the package README as written: an
 * application whose bootstrap/app.php holds those blocks boots, and a login goes through the
 * second factor. A change to either the documentation or the code that breaks the other fails
 * here.
 */
#[CoversClass(TwoFactorAppProvider::class)]
final class TwoFactorDocumentedWiringTest extends TestCase
{
    private TwoFactorTestDatabase $database;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        // Every test boots the documented app again. Under PAM its auth throttle would live in a
        // shared table for the whole process and carry one test's budget into the next. Cores before
        // SharedTables (0.8.18 and earlier, which ^0.8.16 allows) keep the throttle per app.
        if (class_exists(SharedTables::class)) {
            SharedTables::assume(false);
        }
        $this->database = TwoFactorTestDatabase::create(authTables: true);
        foreach (['APP_KEY' => 'base64:' . base64_encode(random_bytes(32)), 'APP_NAME' => 'Acme', 'WEBAUTHN_RP_ID' => false] as $name => $value) {
            $this->environment[$name] = getenv($name);
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        $this->database->drop();
        if (class_exists(SharedTables::class)) {
            SharedTables::assume(null);
        }
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function documentedWirings(): iterable
    {
        $guide = dirname(__DIR__, 4) . '/docs/nimbus/dois-fatores.md';
        $readme = dirname(__DIR__, 2) . '/README.md';
        yield 'guide: TwoFactorAppProvider' => [$guide, '// bootstrap/app.php', []];
        yield 'guide: own provider' => [$guide, '// bootstrap/app.php', ['// app/Providers/TwoFactorProvider.php']];
        yield 'README: TwoFactorAppProvider' => [$readme, '// bootstrap/app.php', []];
    }

    /** @param list<string> $definitions Blocks that declare classes the bootstrap block uses. */
    #[DataProvider('documentedWirings')]
    public function testTheDocumentedBootstrapLogsInThroughTheSecondFactor(string $document, string $bootstrap, array $definitions): void
    {
        foreach ($definitions as $marker) {
            if (!class_exists(\App\Providers\TwoFactorProvider::class, false)) {
                eval(self::block($document, $marker));
            }
        }
        // The own-provider guide has two bootstrap blocks: the provider registration is the last one.
        $code = self::block($document, $bootstrap, last: $definitions !== []);

        $app = $this->application();
        $pairs = new TokenPairIssuer(
            new HmacTokenCodec(str_repeat('s', 32), 'https://auth.example.test', 'orders-api'),
            new RefreshTokens($this->database->databases),
        );
        eval($code);
        // The login route as documented: TwoFactorLogin comes from the container.
        $route = self::block($document, '// routes.php');
        self::assertStringContainsString("\$router->post('auth/login', function (Request \$request, Response \$response, TwoFactorLogin \$login)", $route);
        self::assertStringContainsString('$login->issueLoginToken(', $route);
        $app->post('/auth/login', static fn (Request $request, Response $response, TwoFactorLogin $login): Response
            => $response->json($login->issueLoginToken('user:7', ['orders:read'])));
        $app->boot();

        $client = new TestClient($app);
        $client->postJson('/auth/login')->assertOk()->assertJsonPath('scope', 'orders:read');

        $manager = (new TestClient($app))->actingAs(new TokenPrincipal('user:7', ['*'], 'jti'));
        $secret = $manager->postJson('/auth/two-factor/totp')->assertStatus(201)->json('secret');
        self::assertIsString($secret);
        $codes = $manager->postJson('/auth/two-factor/totp/confirm', ['code' => TOTP::createFromSecret($secret)->now()])
            ->assertOk()->json('recovery_codes');
        self::assertIsArray($codes);
        // The step-up routes are there too (no passkeys configured in this application).
        $manager->postJson('/auth/two-factor/step-up/options', ['action' => 'passkey.add'])
            ->assertNotFound()->assertJsonPath('title', 'Passkeys are not enabled.');

        $challenge = $client->postJson('/auth/login')->assertOk()
            ->assertJsonPath('two_factor_required', true)->json('challenge_token');
        self::assertIsString($challenge);
        $tokens = $client->postJson('/auth/two-factor/challenge', ['challenge_token' => $challenge, 'recovery_code' => $codes[0]])
            ->assertOk()->assertJsonPath('token_type', 'Bearer')->assertJsonPath('scope', 'orders:read');
        self::assertIsString($tokens->json('refresh_token'));
    }

    public function testWithoutTheTwoFactorServiceTheBootSaysWhatIsMissing(): void
    {
        putenv('APP_KEY');
        $app = $this->application();
        $app->provider(new TwoFactorAppProvider(static fn (): never => throw new \LogicException('Not reached.')));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('set APP_KEY and register the ArcanoServiceProvider');
        $app->boot();
    }

    public function testTheIssuerCanComeFromTheContainer(): void
    {
        $app = $this->application();
        $app->container()->instance('tokens', new class implements LoginTokenIssuer {
            public function issueLoginToken(string $subject, array $abilities = ['*']): array
            {
                return ['access_token' => 'token:' . $subject, 'scope' => implode(' ', $abilities)];
            }
        });
        $app->provider(new TwoFactorAppProvider(
            static fn (Container $container): mixed => $container->get('tokens'),
            path: '/account',
            label: static fn (string $subject): string => 'ada@example.test',
        ));
        $app->boot();

        $login = $app->container()->get(TwoFactorLogin::class);
        self::assertInstanceOf(TwoFactorLogin::class, $login);
        self::assertSame(['access_token' => 'token:user:8', 'scope' => '*'], $login->issueLoginToken('user:8'));
        $uri = (new TestClient($app))->actingAs(new TokenPrincipal('user:8', ['*'], 'jti'))
            ->postJson('/account/two-factor/totp')->assertStatus(201)->json('otpauth_uri');
        self::assertIsString($uri);
        self::assertStringContainsString('ada%40example.test', $uri);
    }

    /** An application as bootstrap/app.php has it once the ArcanoServiceProvider is registered. */
    private function application(): App
    {
        $app = new App(discoverPackages: false);
        // What ArcanoServiceProvider::register() binds, and what composer.json discovery registers.
        $app->container()->instance(ArcanoDatabaseProvider::class, $this->database->databases);
        $app->provider(new TwoFactorServiceProvider());
        return $app;
    }

    /** The PHP code block of $document that starts with $marker, without the code fence. */
    private static function block(string $document, string $marker, bool $last = false): string
    {
        $markdown = file_get_contents($document);
        self::assertIsString($markdown, $document);
        preg_match_all('/^```php\n(.*?)^```$/ms', $markdown, $matches);
        $blocks = array_values(array_filter($matches[1], static fn (string $code): bool => str_starts_with($code, $marker)));
        self::assertNotSame([], $blocks, "No PHP block starting with {$marker} in {$document}.");
        return $last ? $blocks[array_key_last($blocks)] : $blocks[0];
    }
}
