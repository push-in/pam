<?php

declare(strict_types=1);

namespace Nimbus\Tests\Auth;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use League\OAuth2\Client\Provider\GenericProvider;
use Nimbus\Auth\LoginTokenIssuer;
use Nimbus\Auth\OAuth\MemoryOAuthStateStore;
use Nimbus\Auth\OAuth\OAuthHttpHandler;
use Nimbus\Auth\OAuth\SocialIdentity;
use Nimbus\Auth\OAuth\SocialLogin;
use Nimbus\Auth\OAuth\SocialUserResolver;
use Nimbus\Http\Client\ConnectionException;
use Nimbus\Http\Client\Http;
use Nimbus\Http\Client\HttpFake;
use Nimbus\Http\Client\OutgoingRequest;
use Nimbus\Http\Client\Response;
use Nimbus\Http\Client\Transport;
use Nimbus\Http\HttpException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(OAuthHttpHandler::class)]
final class OAuthHttpHandlerTest extends TestCase
{
    /** @var list<OutgoingRequest> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->sent = [];
    }

    protected function tearDown(): void
    {
        Http::swap(null);
    }

    /**
     * A client over the handler whose fallback fails the test: these requests must stay on the transport.
     *
     * @param array<string, mixed> $config
     */
    private static function client(array $config = [], ?Transport $transport = null): Client
    {
        $fallback = static function (): never {
            self::fail("The request went to Guzzle's handler instead of the transport.");
        };
        return new Client(['handler' => \GuzzleHttp\HandlerStack::create(new OAuthHttpHandler($transport, $fallback))] + $config);
    }

    public function testTheProviderCallsOfASocialLoginGoThroughTheNimbusTransport(): void
    {
        $fake = $this->provider();
        $login = $this->login(OAuthHttpHandler::client([], $fake));
        $start = $login->authorizationUrl('acme');
        parse_str((string) parse_url($start['authorization_url'], PHP_URL_QUERY), $query);

        $tokens = $login->callback('acme', $start['state'], 'the-code');

        self::assertSame(['subject' => 'user-42', 'abilities' => ['*']], $tokens);
        self::assertCount(2, $this->sent);
        [$exchange, $profile] = $this->sent;
        self::assertSame('POST', $exchange->method);
        self::assertSame('https://provider.test/token', $exchange->url);
        self::assertSame('application/x-www-form-urlencoded', $exchange->header('content-type'));
        $form = $exchange->data();
        self::assertSame('the-code', $form['code'] ?? null);
        $verifier = $form['code_verifier'] ?? null;
        self::assertIsString($verifier);
        self::assertSame($query['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='));
        self::assertSame(OAuthHttpHandler::DEFAULT_TIMEOUT, $exchange->timeout);
        self::assertTrue($exchange->verifyTls);
        self::assertSame(0, $exchange->maxRedirects, "Guzzle's redirect middleware follows redirects");
        self::assertSame('GET', $profile->method);
        self::assertSame('https://provider.test/user', $profile->url);
        self::assertSame('Bearer provider-token', $profile->header('authorization'));
    }

    public function testHttpFakeStubsTheProviderWithoutPassingATransport(): void
    {
        $fake = Http::fake([
            'provider.test/token' => ['access_token' => 'provider-token', 'token_type' => 'bearer'],
            'provider.test/user' => ['id' => 7, 'email' => 'grace@example.com'],
        ]);
        $login = $this->login(self::client(), static function (SocialIdentity $identity): string {
            return 'user-' . $identity->id;
        });
        $start = $login->authorizationUrl('acme');

        self::assertSame('user-7', $login->callback('acme', $start['state'], 'the-code')['subject']);
        $fake->assertSentCount(2);
        $fake->assertSent(static fn (OutgoingRequest $request): bool => $request->url === 'https://provider.test/token');
    }

    public function testTimeoutAndTlsVerificationComeFromTheGuzzleOptions(): void
    {
        $fake = new HttpFake(function (OutgoingRequest $request): Response {
            $this->sent[] = $request;
            return Http::response('ok');
        });
        $client = self::client(['timeout' => 7, 'verify' => false], $fake);

        self::assertSame('ok', (string) $client->request('GET', 'https://provider.test/a')->getBody());
        $client->request('GET', 'https://provider.test/b', ['timeout' => 9000]);

        self::assertSame(7.0, $this->sent[0]->timeout);
        self::assertFalse($this->sent[0]->verifyTls);
        self::assertSame(3600.0, $this->sent[1]->timeout, 'the transport allows at most an hour');
    }

    public function testAProviderThatCannotBeReachedIsAnUnauthorizedLogin(): void
    {
        $fake = new HttpFake(['provider.test/*' => Http::failedConnection('Connection refused.')]);
        $login = $this->login(self::client([], $fake));
        $start = $login->authorizationUrl('acme');

        try {
            $login->callback('acme', $start['state'], 'the-code');
            self::fail('An unreachable provider must not issue a token.');
        } catch (HttpException $error) {
            self::assertSame(401, $error->status);
        }

        try {
            self::client([], $fake)->request('GET', 'https://provider.test/user');
            self::fail('A connection failure is a Guzzle ConnectException.');
        } catch (ConnectException $error) {
            self::assertSame('Connection refused.', $error->getMessage());
            self::assertInstanceOf(ConnectionException::class, $error->getPrevious());
            self::assertSame('https://provider.test/user', (string) $error->getRequest()->getUri());
        }
    }

    public function testErrorStatusesAndRedirectsAreGuzzles(): void
    {
        $fake = new HttpFake([
            'provider.test/missing' => Http::response(['error' => 'not_found'], 404),
            'provider.test/old' => Http::response('', 302, ['location' => 'https://provider.test/new']),
            'provider.test/new' => function (OutgoingRequest $request): Response {
                $this->sent[] = $request;
                return Http::response('moved here', 200, ['transfer-encoding' => 'chunked', 'x-served-by' => 'new']);
            },
        ]);
        $client = self::client([], $fake);

        try {
            $client->request('GET', 'https://provider.test/missing');
            self::fail('http_errors turns a 404 into a ClientException.');
        } catch (ClientException $error) {
            self::assertSame(404, $error->getResponse()->getStatusCode());
        }

        $response = $client->request('GET', 'https://provider.test/old');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('moved here', (string) $response->getBody());
        self::assertSame('new', $response->getHeaderLine('x-served-by'));
        self::assertFalse($response->hasHeader('transfer-encoding'), 'the transport already decoded the chunked body');
        self::assertCount(1, $this->sent);
        $fake->assertSentCount(3);
    }

    public function testAStreamedRequestBodyIsSentWholeWithoutItsChunkedFraming(): void
    {
        $fake = new HttpFake(function (OutgoingRequest $request): Response {
            $this->sent[] = $request;
            return Http::response('');
        });
        $parts = ['code=', 'abc'];
        $body = new PumpStream(static function () use (&$parts): string|false {
            return array_shift($parts) ?? false;
        });

        self::client([], $fake)->request('POST', 'https://provider.test/token', ['body' => $body]);

        self::assertSame('code=abc', $this->sent[0]->body);
        self::assertNull($this->sent[0]->header('transfer-encoding'));
        self::assertNull($this->sent[0]->header('expect'), 'the transport would read the interim 100 as the response');
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string>}> */
    public static function requestsForGuzzle(): iterable
    {
        yield 'proxy' => [['proxy' => 'http://proxy.test:3128'], []];
        yield 'client certificate' => [['cert' => '/etc/client.pem'], []];
        yield 'CA bundle' => [['verify' => '/etc/ca.pem'], []];
        yield 'sink' => [['sink' => 'php://memory'], []];
        yield 'streamed response' => [['stream' => true], []];
        yield 'progress callback' => [['progress' => static function (): void {
        }], []];
        yield 'HTTP/2' => [['version' => '2.0'], []];
        yield 'digest credentials' => [['auth' => ['user', 'secret', 'digest']], []];
        yield 'compressed response' => [[], ['accept-encoding' => 'gzip']];
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, string> $headers
     */
    #[DataProvider('requestsForGuzzle')]
    public function testWhatTheTransportCannotDoGoesToGuzzlesHandler(array $options, array $headers): void
    {
        $fake = new HttpFake();
        $guzzle = new MockHandler([new GuzzleResponse(200, [], 'from guzzle')]);
        $client = new Client(['handler' => new OAuthHttpHandler($fake, $guzzle)]);

        $response = $client->request('GET', 'https://provider.test/user', $options + ['headers' => $headers]);

        self::assertSame('from guzzle', (string) $response->getBody());
        $fake->assertSentCount(0);
    }

    public function testBasicCredentialsStayOnTheTransport(): void
    {
        $fake = new HttpFake(function (OutgoingRequest $request): Response {
            $this->sent[] = $request;
            return Http::response('');
        });

        self::client([], $fake)->request('GET', 'https://provider.test/user', ['auth' => ['client', 'secret']]);

        self::assertSame('Basic ' . base64_encode('client:secret'), $this->sent[0]->header('authorization'));
    }

    public function testARequestTheTransportRefusesGoesToGuzzlesHandler(): void
    {
        $refusing = new class implements Transport {
            public function send(OutgoingRequest $request): Response
            {
                throw new \InvalidArgumentException('Only valid http and https URLs are supported.');
            }

            public function sendConcurrently(array $requests): array
            {
                return [];
            }
        };
        $guzzle = new MockHandler([new GuzzleResponse(200, [], 'from guzzle')]);
        $client = new Client(['handler' => new OAuthHttpHandler($refusing, $guzzle)]);
        $parts = ['code=', 'abc'];
        $body = new PumpStream(static function () use (&$parts): string|false {
            return array_shift($parts) ?? false;
        });

        self::assertSame('from guzzle', (string) $client->request('POST', 'https://user:pass@provider.test/', ['body' => $body])->getBody());
        $sent = $guzzle->getLastRequest();
        self::assertNotNull($sent);
        self::assertSame('code=abc', (string) $sent->getBody(), 'the body the handler read still reaches Guzzle');
    }

    public function testOnlyThePamClientOrAFakeReplacesGuzzlesHandler(): void
    {
        $real = new class implements Transport {
            public int $calls = 0;

            public function send(OutgoingRequest $request): Response
            {
                ++$this->calls;
                return Http::response('from the transport');
            }

            public function sendConcurrently(array $requests): array
            {
                return [];
            }
        };
        Http::swap(new \Nimbus\Http\Client\Factory($real));
        $guzzle = new MockHandler([new GuzzleResponse(200, [], 'from guzzle')]);
        $client = new Client(['handler' => new OAuthHttpHandler(null, $guzzle)]);

        self::assertSame('from guzzle', (string) $client->request('GET', 'https://provider.test/user')->getBody());
        self::assertSame(0, $real->calls, 'another transport blocks like Guzzle and loses its options');
    }

    private function provider(): HttpFake
    {
        return new HttpFake([
            'provider.test/token' => function (OutgoingRequest $request): Response {
                $this->sent[] = $request;
                return Http::response(['access_token' => 'provider-token', 'token_type' => 'bearer']);
            },
            'provider.test/user' => function (OutgoingRequest $request): Response {
                $this->sent[] = $request;
                return Http::response(['id' => 42, 'email' => 'ada@example.com']);
            },
        ]);
    }

    /** @param (\Closure(SocialIdentity): string)|null $resolve */
    private function login(Client $http, ?\Closure $resolve = null): SocialLogin
    {
        $provider = new GenericProvider([
            'clientId' => 'client',
            'clientSecret' => 'secret',
            'redirectUri' => 'https://app.test/callback',
            'urlAuthorize' => 'https://provider.test/authorize',
            'urlAccessToken' => 'https://provider.test/token',
            'urlResourceOwnerDetails' => 'https://provider.test/user',
        ], ['httpClient' => $http]);
        $resolver = new class ($resolve ?? static fn (SocialIdentity $identity): string => 'user-' . $identity->id) implements SocialUserResolver {
            /** @param \Closure(SocialIdentity): string $resolve */
            public function __construct(private \Closure $resolve)
            {
            }

            public function resolve(SocialIdentity $identity): string
            {
                return ($this->resolve)($identity);
            }
        };
        $issuer = new class implements LoginTokenIssuer {
            public function issueLoginToken(string $subject, array $abilities = ['*']): array
            {
                return ['subject' => $subject, 'abilities' => $abilities];
            }
        };
        return new SocialLogin(['acme' => $provider], new MemoryOAuthStateStore(), $resolver, $issuer);
    }
}
