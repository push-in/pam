<?php

declare(strict_types=1);

namespace Nimbus\Tests\Integrity;

use AppAttest\AppId;
use AppAttest\CategoryPolicy;
use AppAttest\Environment;
use AppAttest\Testing\TestAuthority;
use AppAttest\Testing\TestDevice;
use AppAttest\ValidationCategory;
use AppAttest\Verifier;
use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Repository;
use Nimbus\Http\Client\Factory;
use Nimbus\Http\Client\Http;
use Nimbus\Http\Client\OutgoingRequest;
use Nimbus\Http\HttpException;
use Nimbus\Integrity\AppAttestVerifier;
use Nimbus\Integrity\DatabaseAppAttestKeyStore;
use Nimbus\Integrity\GoogleAccessTokens;
use Nimbus\Integrity\IntegrityNonces;
use Nimbus\Integrity\PlayIntegrityVerifier;
use Nimbus\Integrity\RequireIntegrity;
use Nimbus\Integrity\ServiceAccount;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RequireIntegrity::class)]
final class RequireIntegrityTest extends TestCase
{
    private ?IntegrityTestDatabase $database = null;

    private IntegrityNonces $nonces;

    private MemoryLogger $logger;

    /** The request hash that Google reports for the next token. */
    private string $signedHash = '';

    protected function setUp(): void
    {
        $this->nonces = new IntegrityNonces(new Repository(new MemoryStore()));
        $this->logger = new MemoryLogger();
    }

    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    public function testAnAndroidRequestPassesOnceWithATokenForItsBody(): void
    {
        $middleware = new RequireIntegrity($this->nonces, 'payment', play: $this->play(), logger: $this->logger);
        $body = $this->body('payment');
        $this->signedHash = base64_encode(hash('sha256', $body, true));
        $headers = ['x-integrity-token' => [PlayIntegrityVerifierTest::TOKEN]];

        self::assertSame(204, $this->send($middleware, $body, $headers));
        self::assertSame(401, $this->send($middleware, $body, $headers), 'the nonce is spent');

        // A token for another body: a request whose amount was changed on the way.
        $body = $this->body('payment');
        $this->signedHash = base64_encode(hash('sha256', $body, true));
        self::assertSame(401, $this->send($middleware, str_replace('1500', '9999', $body), $headers));

        $this->assertLoggedWithoutSecrets(['invalid_nonce', 'request_hash_mismatch'], [PlayIntegrityVerifierTest::TOKEN, $body]);
    }

    public function testAnIphoneRequestPassesOnceWithAnAssertionOverItsBody(): void
    {
        [$verifier, $device] = $this->appAttest();
        $middleware = new RequireIntegrity($this->nonces, 'payment', appAttest: $verifier, logger: $this->logger);
        $body = $this->body('payment');
        $assertion = base64_encode($device->assert($body));
        $headers = ['x-app-attest-key-id' => [base64_encode($device->keyId)], 'x-app-attest-assertion' => [$assertion]];

        self::assertSame(204, $this->send($middleware, $body, $headers));
        self::assertSame(401, $this->send($middleware, $body, $headers), 'the nonce is spent');

        // A new nonce does not make the old assertion good: it signed the old body.
        $next = $this->body('payment');
        self::assertSame(401, $this->send($middleware, $next, $headers));
        $headers['x-app-attest-assertion'] = [base64_encode($device->assert($next))];
        self::assertSame(401, $this->send($middleware, $next, $headers), 'the nonce of the refused request was spent');
        $last = $this->body('payment');
        $headers['x-app-attest-assertion'] = [base64_encode($device->assert($last))];
        self::assertSame(204, $this->send($middleware, $last, $headers));

        $this->assertLoggedWithoutSecrets(['invalid_nonce', 'invalid_signature', 'invalid_nonce'], [$assertion, $body]);
    }

    public function testRequestsWithoutAProofOrNonceAreRefusedBeforeAnyCheck(): void
    {
        $http = new Factory();
        $fake = $http->fake()->preventStrayRequests();
        $tokens = new GoogleAccessTokens(ServiceAccount::fromJson(PlayIntegrityVerifierTest::serviceAccountJson()), $http);
        $middleware = new RequireIntegrity(
            $this->nonces,
            'payment',
            play: new PlayIntegrityVerifier(PlayIntegrityVerifierTest::PACKAGE, $tokens, $http),
            logger: $this->logger,
        );
        $token = ['x-integrity-token' => [PlayIntegrityVerifierTest::TOKEN]];

        self::assertSame(401, $this->send($middleware, $this->body('payment'), []));
        self::assertSame(401, $this->send($middleware, $this->body('payment'), ['x-app-attest-key-id' => ['a'], 'x-app-attest-assertion' => ['b']]), 'no App Attest verifier');
        self::assertSame(401, $this->send($middleware, '{"amount":1500}', $token));
        self::assertSame(401, $this->send($middleware, 'not json', $token));
        self::assertSame(401, $this->send($middleware, $this->body('login'), $token), 'a nonce for another purpose');
        $fake->assertNothingSent();

        self::assertSame(['missing_proof', 'missing_proof', 'invalid_nonce', 'invalid_nonce', 'invalid_nonce'], array_map(
            static fn (array $record): mixed => $record['context']['reason'] ?? null,
            $this->logger->records,
        ));
    }

    public function testABoundNonceIsSpentOnlyForItsCaller(): void
    {
        $caller = 'user-1';
        $middleware = new RequireIntegrity(
            $this->nonces,
            'payment',
            play: $this->play(),
            logger: $this->logger,
            binding: static function (Request $request) use (&$caller): ?string {
                return $caller;
            },
        );
        $headers = ['x-integrity-token' => [PlayIntegrityVerifierTest::TOKEN]];
        $body = json_encode(['amount' => 1500, 'nonce' => $this->nonces->issue('payment', 'user-1')], JSON_THROW_ON_ERROR);
        $this->signedHash = base64_encode(hash('sha256', $body, true));

        $caller = 'user-2';
        self::assertSame(401, $this->send($middleware, $body, $headers), 'another caller');
        $caller = null;
        self::assertSame(401, $this->send($middleware, $body, $headers), 'no caller');
        $caller = 'user-1';
        self::assertSame(204, $this->send($middleware, $body, $headers), 'the refusals did not spend it');
        self::assertSame(401, $this->send($middleware, $body, $headers), 'spent');

        // An unbound nonce still passes for an identified caller.
        $body = $this->body('payment');
        $this->signedHash = base64_encode(hash('sha256', $body, true));
        self::assertSame(204, $this->send($middleware, $body, $headers));

        $this->assertLoggedWithoutSecrets(['invalid_nonce', 'invalid_nonce', 'invalid_nonce'], [PlayIntegrityVerifierTest::TOKEN, 'user-1']);
    }

    public function testItNeedsAVerifier(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RequireIntegrity($this->nonces, 'payment');
    }

    private function body(string $purpose): string
    {
        return json_encode(['amount' => 1500, 'nonce' => $this->nonces->issue($purpose)], JSON_THROW_ON_ERROR);
    }

    /**
     * 204 when the request reached the handler, else the status of the refusal.
     *
     * @param array<string, list<string>> $headers
     */
    private function send(RequireIntegrity $middleware, string $body, array $headers): int
    {
        $handler = new class implements RequestHandlerInterface {
            public bool $called = false;

            public function handle(Request $request, Response $response): Response
            {
                $this->called = true;
                return $response->status(204);
            }
        };
        try {
            $middleware->process(new Request('POST', '/payments', [], $headers, $body), new Response(), $handler);
        } catch (HttpException $refusal) {
            self::assertFalse($handler->called);
            return $refusal->status;
        }
        self::assertTrue($handler->called);
        return 204;
    }

    private function play(): PlayIntegrityVerifier
    {
        $http = new Factory();
        $http->fake([
            'oauth2.googleapis.com/token' => ['access_token' => 'ya29.test', 'expires_in' => 3599],
            'playintegrity.googleapis.com/*' => fn (OutgoingRequest $request): \Nimbus\Http\Client\Response => Http::response(
                PlayIntegrityVerifierTest::verdict($this->signedHash, time() * 1000),
            ),
        ])->preventStrayRequests();
        $tokens = new GoogleAccessTokens(ServiceAccount::fromJson(PlayIntegrityVerifierTest::serviceAccountJson()), $http);
        return new PlayIntegrityVerifier(PlayIntegrityVerifierTest::PACKAGE, $tokens, $http);
    }

    /** @return array{AppAttestVerifier, TestDevice} */
    private function appAttest(): array
    {
        $appId = new AppId('ABCDE12345', 'com.example.pam');
        $authority = TestAuthority::create();
        $this->database = IntegrityTestDatabase::create();
        $verifier = new AppAttestVerifier(
            new Verifier($appId, Environment::Production, CategoryPolicy::only(ValidationCategory::AppStore), $authority->rootPem()),
            new DatabaseAppAttestKeyStore($this->database->databases),
        );
        $device = $authority->device($appId, Environment::Production, ValidationCategory::AppStore);
        $challenge = $this->nonces->issue('attest');
        $verifier->attest(base64_encode($device->keyId), base64_encode($device->attest(hash('sha256', $challenge, true))), $challenge);
        return [$verifier, $device];
    }

    /**
     * @param list<string> $reasons
     * @param list<string> $secrets
     */
    private function assertLoggedWithoutSecrets(array $reasons, array $secrets): void
    {
        self::assertSame($reasons, array_map(
            static fn (array $record): mixed => $record['context']['reason'] ?? null,
            $this->logger->records,
        ));
        $dump = $this->logger->dump();
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $dump);
            self::assertStringNotContainsString(json_encode($secret, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $dump);
        }
        self::assertDoesNotMatchRegularExpression('/[A-Za-z0-9_-]{43}/', $dump, 'no nonce in the log');
    }
}
