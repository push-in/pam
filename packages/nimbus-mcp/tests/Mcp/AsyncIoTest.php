<?php

declare(strict_types=1);

namespace Nimbus\Tests\Mcp;

use Mcp\Client\Client;
use Mcp\Client\Handler\Request\ElicitationCallbackInterface;
use Mcp\Client\Handler\Request\ElicitationRequestHandler;
use Mcp\Client\Transport\HttpTransport;
use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Enum\ElicitAction;
use Mcp\Schema\Request\ElicitRequest;
use Mcp\Schema\Result\ElicitResult;
use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Cache\Repository;
use Nimbus\Mcp\McpServer;
use Nimbus\Mcp\Support\PamFiberScheduler;
use Nimbus\Tests\Mcp\Support\InProcessHttpClient;
use Nimbus\Tests\Mcp\Support\PamLoop;
use Nimbus\Tests\Mcp\Support\SuspendingStore;
use Nimbus\Tests\Mcp\Support\TokenAuthenticator;
use Pam\Async\FiberContext;
use Pam\Http\Psr7\Factory;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Handlers and the SDK's discovery cache wait on PAM's asynchronous I/O inside the fibers the
 * SDK runs them in (QA of #1381: every Redis call there failed the request).
 */
#[CoversClass(PamFiberScheduler::class)]
final class AsyncIoTest extends TestCase
{
    private App $app;
    private SuspendingStore $store;
    private McpServer $mcp;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('Pam\\Async\\delay')) {
            require_once dirname(__DIR__, 4) . '/runtime/async.php';
        }
    }

    protected function setUp(): void
    {
        $this->app = new App(false);
        $this->store = new SuspendingStore();
        $container = $this->app->container();
        $container->instance(Authenticator::class, new TokenAuthenticator());
        // The MCP sessions and the discovery cache both go through the waiting store.
        $container->instance(Repository::class, new Repository($this->store));
        $this->mcp = new McpServer('shop', '1.2.3', basePath: __DIR__ . '/Fixtures', discover: ['Async']);
        $this->mcp->mount($this->app);
    }

    public function testToolsAndDiscoveryWaitOnTheStoreOutsideAnyFiber(): void
    {
        // The SDK client drives the requests from {main}, as `mcp:stdio` does.
        $client = Client::builder()->setClientInfo('test', '1.0.0')->build();
        $factory = new Factory();
        $client->connect(new HttpTransport('http://localhost/mcp', ['Authorization' => 'Bearer token-alice'], new InProcessHttpClient($this->app), $factory, $factory));

        $names = array_map(static fn ($tool): string => $tool->name, $client->listTools()->tools);
        sort($names);
        self::assertSame(['confirm_between_waits', 'request_id', 'wait_then_whoami'], $names);

        $started = microtime(true);
        $result = $client->callTool('wait_then_whoami', ['ms' => 50]);
        $elapsed = microtime(true) - $started;
        self::assertFalse($result->isError);
        self::assertInstanceOf(TextContent::class, $result->content[0]);
        self::assertSame('alice', $result->content[0]->text);
        self::assertGreaterThanOrEqual(0.05, $elapsed, 'delay() inside a tool waits its full time');
        self::assertGreaterThan(0, $this->store->waits);
        $client->disconnect();
    }

    public function testAHandlerThatWaitsCanStillParkForTheClient(): void
    {
        $asked = 0;
        $client = Client::builder()
            ->setClientInfo('test', '1.0.0')
            ->setCapabilities(new ClientCapabilities(elicitation: true))
            ->addRequestHandler(new ElicitationRequestHandler(new class ($asked) implements ElicitationCallbackInterface {
                public function __construct(private int &$asked)
                {
                }

                public function __invoke(ElicitRequest $request): ElicitResult
                {
                    ++$this->asked;

                    return new ElicitResult(ElicitAction::Accept, ['ok' => true]);
                }
            }))
            ->build();
        $factory = new Factory();
        $client->connect(new HttpTransport('http://localhost/mcp', ['Authorization' => 'Bearer token-bob'], new InProcessHttpClient($this->app), $factory, $factory));

        $result = $client->callTool('confirm_between_waits');

        self::assertSame(1, $asked);
        self::assertInstanceOf(TextContent::class, $result->content[0]);
        self::assertSame('bob confirmed', $result->content[0]->text);
        $client->disconnect();
    }

    public function testConcurrentRequestsHandTheirWaitsToThePamServerAndKeepTheirPrincipals(): void
    {
        $sessions = [];
        foreach (['alice', 'bob'] as $user) {
            $sessions[$user] = (new PamLoop())->run(['open' => fn (): string => $this->open($user)])['open'];
        }

        $loop = new PamLoop();
        $started = microtime(true);
        $results = $loop->run([
            'alice' => fn (): array => $this->call('alice', $sessions['alice'], 80),
            'bob' => fn (): array => $this->call('bob', $sessions['bob'], 80),
        ]);
        $elapsed = microtime(true) - $started;

        foreach (['alice', 'bob'] as $user) {
            self::assertSame(200, $results[$user]['status'], $results[$user]['body']);
            self::assertStringContainsString('"text":"' . $user . '"', $results[$user]['body']);
            self::assertStringNotContainsString('"isError":true', $results[$user]['body']);
        }
        self::assertGreaterThan(2, $loop->suspensions, 'the waits reach the server through the request fibers');
        // Two 80 ms waits overlap: neither request blocks the worker while it waits.
        self::assertLessThan(0.155, $elapsed);
    }

    public function testTheHandlerSeesThePamFiberContextOfItsRequest(): void
    {
        $session = (new PamLoop())->run(['open' => fn (): string => $this->open('alice')])['open'];

        $response = (new PamLoop())->run(['call' => function () use ($session): array {
            FiberContext::set('pam.request_id', 'req-42');

            return $this->post('alice', $session, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'request_id', 'arguments' => new \stdClass()]]);
        }])['call'];

        self::assertStringContainsString('"text":"req-42"', $response['body']);
    }

    public function testTheFirstRequestsOfAColdWorkerShareOneBuildAndSeeEveryTool(): void
    {
        // Both requests reach the server while the first build still waits on the cache.
        $results = (new PamLoop())->run([
            'alice' => fn (): array => $this->call('alice', $this->open('alice'), 1),
            'bob' => fn (): array => $this->call('bob', $this->open('bob'), 1),
        ]);

        self::assertSame(1, $this->mcp->builds());
        foreach (['alice', 'bob'] as $user) {
            self::assertStringContainsString('"text":"' . $user . '"', $results[$user]['body']);
        }
    }

    /** Opens an initialized MCP session for $user and returns its id. */
    private function open(string $user): string
    {
        $initialize = $this->post($user, null, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'raw', 'version' => '1.0.0'],
        ]]);
        $session = $initialize['headers']['mcp-session-id'][0] ?? '';
        self::assertNotSame('', $session, $initialize['body']);
        self::assertSame(202, $this->post($user, $session, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])['status']);

        return $session;
    }

    /** @return array{status: int, headers: array<string, list<string>>, body: string, chunks: list<string>} */
    private function call(string $user, string $session, int $ms): array
    {
        return $this->post($user, $session, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
            'name' => 'wait_then_whoami',
            'arguments' => ['ms' => $ms],
        ]]);
    }

    /**
     * @param array<string, mixed> $message
     * @return array{status: int, headers: array<string, list<string>>, body: string, chunks: list<string>}
     */
    private function post(string $user, ?string $session, array $message): array
    {
        $headers = [
            'host' => ['localhost'],
            'accept' => ['application/json, text/event-stream'],
            'content-type' => ['application/json'],
            'authorization' => ["Bearer token-{$user}"],
        ];
        if ($session !== null) {
            $headers['mcp-session-id'] = [$session];
        }

        return $this->app->handle(new Request('POST', '/mcp', [], $headers, json_encode($message, JSON_THROW_ON_ERROR)), new Response())->export();
    }
}
