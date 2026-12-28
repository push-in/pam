<?php

declare(strict_types=1);

namespace Nimbus\Tests\Mcp;

use Mcp\Client\Client;
use Mcp\Client\Exception\RequestException;
use Mcp\Client\Transport\HttpTransport;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Content\TextResourceContents;
use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Repository;
use Nimbus\Mcp\McpServer;
use Nimbus\Tests\Mcp\Fixtures\Tools\PriceList;
use Nimbus\Tests\Mcp\Support\InProcessHttpClient;
use Nimbus\Tests\Mcp\Support\RecordingStore;
use Nimbus\Tests\Mcp\Support\TokenAuthenticator;
use Pam\Http\Psr7\Factory;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(McpServer::class)]
final class McpServerTest extends TestCase
{
    private App $app;
    private McpServer $mcp;
    private RecordingStore $store;

    protected function setUp(): void
    {
        $this->app = new App(false);
        $this->store = new RecordingStore();
        $container = $this->app->container();
        $container->instance(Authenticator::class, new TokenAuthenticator());
        $container->instance(Repository::class, new Repository($this->store));
        $container->singleton(PriceList::class, static fn (): PriceList => new PriceList());
        $this->mcp = new McpServer('shop', '1.2.3', basePath: __DIR__ . '/Fixtures', discover: ['Tools']);
        $this->mcp->mount($this->app);
    }

    public function testToolsAndResourcesAnswerTheSdkClientOverStreamableHttp(): void
    {
        $client = $this->client('alice');

        self::assertSame('shop', $client->getServerInfo()?->name);
        $names = array_map(static fn ($tool): string => $tool->name, $client->listTools()->tools);
        sort($names);
        self::assertSame(['count_calls', 'product_price', 'whoami'], $names);

        $result = $client->callTool('product_price', ['sku' => 'sku-1']);
        self::assertFalse($result->isError);
        self::assertInstanceOf(TextContent::class, $result->content[0]);
        self::assertSame('1990', $result->content[0]->text);

        try {
            $client->callTool('product_price', ['sku' => 'nope']);
            self::fail('a tool that throws must answer with an error');
        } catch (RequestException $error) {
            self::assertSame('Error while executing tool', $error->getMessage());
        }

        $resource = $client->readResource('catalog://currency');
        self::assertInstanceOf(TextResourceContents::class, $resource->contents[0]);
        self::assertSame(['currency' => 'BRL'], json_decode($resource->contents[0]->text, true));
        $client->disconnect();
    }

    public function testWithoutAValidTokenTheRequestEndsWith401BeforeTheSdk(): void
    {
        foreach ([[], ['authorization' => 'Bearer wrong']] as $headers) {
            $response = $this->post(self::initialize(), $headers);
            self::assertSame(401, $response['status']);
            self::assertStringStartsWith('application/problem+json', $response['headers']['content-type'][0] ?? '');
        }
        self::assertSame(0, $this->mcp->builds(), 'the SDK server must not even be built');

        self::assertSame(200, $this->post(self::initialize(), ['authorization' => 'Bearer token-alice'])['status']);
    }

    public function testAHostOutsideTheAllowedListIsRefusedByTheRebindingProtection(): void
    {
        $response = $this->post(self::initialize(), ['authorization' => 'Bearer token-alice', 'host' => 'attacker.example']);

        self::assertSame(403, $response['status']);
    }

    public function testRequestsOnOneWorkerKeepSessionsApartAndBoundToTheirPrincipal(): void
    {
        $alice = $this->post(self::initialize(), ['authorization' => 'Bearer token-alice']);
        $bob = $this->post(self::initialize(), ['authorization' => 'Bearer token-bob']);
        $aliceSession = $alice['headers']['mcp-session-id'][0] ?? '';
        $bobSession = $bob['headers']['mcp-session-id'][0] ?? '';
        self::assertNotSame('', $aliceSession);
        self::assertNotSame('', $bobSession);
        self::assertNotSame($aliceSession, $bobSession);

        foreach ([$aliceSession => 'alice', $bobSession => 'bob'] as $session => $user) {
            $initialized = $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], [
                'authorization' => "Bearer token-{$user}",
                'mcp-session-id' => $session,
            ]);
            self::assertSame(202, $initialized['status']);
        }

        $stolen = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], [
            'authorization' => 'Bearer token-bob',
            'mcp-session-id' => $aliceSession,
        ]);
        self::assertNotSame(200, $stolen['status'], 'bob must not use the session alice opened');
        self::assertStringNotContainsString('product_price', $stolen['body']);

        $own = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], [
            'authorization' => 'Bearer token-alice',
            'mcp-session-id' => $aliceSession,
        ]);
        self::assertSame(200, $own['status']);
        self::assertStringContainsString('product_price', $own['body']);

        $ended = $this->request('DELETE', '', ['authorization' => 'Bearer token-alice', 'mcp-session-id' => $aliceSession]);
        self::assertLessThan(300, $ended['status']);
        $stillOpen = $this->post(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list'], [
            'authorization' => 'Bearer token-bob',
            'mcp-session-id' => $bobSession,
        ]);
        self::assertSame(200, $stillOpen['status'], 'ending one session leaves the other open');
    }

    public function testTheServerAndItsDiscoveryAreBuiltOncePerWorker(): void
    {
        $first = $this->client('alice');
        $first->callTool('product_price', ['sku' => 'sku-1']);
        $second = $this->client('bob');
        $second->listTools();
        $first->disconnect();
        $second->disconnect();

        self::assertSame(1, $this->mcp->builds());

        // Interleaved requests of two users on the same worker each see their own principal.
        $alice = $this->client('alice');
        $bob = $this->client('bob');
        foreach (['alice' => $alice, 'bob' => $bob, 'alice ' => $alice] as $user => $client) {
            $result = $client->callTool('whoami');
            self::assertInstanceOf(TextContent::class, $result->content[0]);
            self::assertSame(trim($user), $result->content[0]->text);
        }
        $alice->disconnect();
        $bob->disconnect();

        $discovery = array_filter(
            $this->store->keys(),
            static fn (string $key): bool => str_contains($key, 'mcp_discovery'),
        );
        self::assertNotSame([], $discovery, 'discovery results are cached in the Nimbus cache');

        // A second worker (new McpServer, same shared cache) reads the cached discovery.
        $worker = new McpServer('shop', '1.2.3', basePath: __DIR__ . '/Fixtures', discover: ['Tools']);
        $tools = $worker->server($this->app->container());
        self::assertSame(1, $worker->builds());
        self::assertNotNull($tools);
    }

    public function testSessionsLiveInTheNimbusCacheUnderThePackagePrefix(): void
    {
        $this->post(self::initialize(), ['authorization' => 'Bearer token-alice']);

        $sessions = array_filter(
            $this->store->keys(),
            static fn (string $key): bool => str_starts_with($key, 'nimbus-mcp:session-'),
        );
        self::assertCount(1, $sessions);
    }

    public function testAnUnauthenticatedMountAnswersWithoutAToken(): void
    {
        $app = new App(false);
        $app->container()->instance(Repository::class, new Repository(new MemoryStore()));
        (new McpServer('open', '1.0.0', basePath: __DIR__ . '/Fixtures', discover: ['Tools']))->mount($app, '/tools', authenticated: false);
        $this->app = $app;

        $response = $this->request('POST', '/tools', [], json_encode(self::initialize(), JSON_THROW_ON_ERROR));

        self::assertSame(200, $response['status']);
    }

    public function testAHostWithUserinfoGets400AndAnHttpsOriginOfTheAllowedHostIsServed(): void
    {
        $app = new App(false);
        $app->container()->instance(Repository::class, new Repository(new MemoryStore()));
        (new McpServer('open', '1.0.0', allowedHosts: ['api.example.com']))->mount($app, '/mcp', authenticated: false);
        $this->app = $app;
        $initialize = json_encode(self::initialize(), JSON_THROW_ON_ERROR);

        $smuggled = $this->request('POST', '', ['host' => 'api.example.com:1@evil.example', 'origin' => 'http://evil.example'], $initialize);
        self::assertSame(400, $smuggled['status']);

        $previous = $_SERVER['HTTPS'] ?? null;
        $_SERVER['HTTPS'] = 'on';
        try {
            $sameOrigin = $this->request('POST', '', ['host' => 'api.example.com', 'origin' => 'https://api.example.com'], $initialize);
        } finally {
            if ($previous === null) {
                unset($_SERVER['HTTPS']);
            } else {
                $_SERVER['HTTPS'] = $previous;
            }
        }
        self::assertSame(200, $sameOrigin['status'], $sameOrigin['body']);
    }

    public function testSessionsInAMemoryStoreWithSeveralWorkersAreLoggedOncePerWorker(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'mcp-log');
        $previousLog = ini_set('error_log', (string) $log);
        $previousWorkers = getenv('PAM_WORKER_COUNT');
        try {
            foreach (['1' => 0, '4' => 1] as $workers => $expected) {
                putenv("PAM_WORKER_COUNT={$workers}");
                file_put_contents((string) $log, '');
                $container = (new App(false))->container();
                $container->instance(Repository::class, new Repository(new MemoryStore()));
                $worker = new McpServer('shop', '1.2.3');
                $worker->server($container);
                $worker->server($container);
                $lines = array_filter(explode("\n", (string) file_get_contents((string) $log)), static fn (string $line): bool => str_contains($line, 'nimbus-mcp: MCP sessions are in a MemoryStore'));
                self::assertCount($expected, $lines, "{$workers} worker(s)");
            }
        } finally {
            putenv($previousWorkers === false ? 'PAM_WORKER_COUNT' : "PAM_WORKER_COUNT={$previousWorkers}");
            ini_set('error_log', $previousLog === false ? '' : $previousLog);
            @unlink((string) $log);
        }
    }

    private function client(string $user): Client
    {
        $client = Client::builder()->setClientInfo('test', '1.0.0')->build();
        $factory = new Factory();
        $client->connect(new HttpTransport(
            'http://localhost/mcp',
            ['Authorization' => "Bearer token-{$user}"],
            new InProcessHttpClient($this->app),
            $factory,
            $factory,
        ));

        return $client;
    }

    /** @return array<string, mixed> */
    private static function initialize(): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'raw', 'version' => '1.0.0'],
        ]];
    }

    /**
     * @param array<string, mixed> $message
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, list<string>>, body: string, chunks: list<string>}
     */
    private function post(array $message, array $headers = []): array
    {
        return $this->request('POST', '', $headers, json_encode($message, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, list<string>>, body: string, chunks: list<string>}
     */
    private function request(string $method, string $path, array $headers = [], string $body = ''): array
    {
        $normalized = [
            'host' => ['localhost'],
            'accept' => ['application/json, text/event-stream'],
            'content-type' => ['application/json'],
        ];
        foreach ($headers as $name => $value) {
            $normalized[strtolower($name)] = [$value];
        }

        return $this->app->handle(new Request($method, $path === '' ? '/mcp' : $path, [], $normalized, $body), new Response())->export();
    }
}
