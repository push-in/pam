<?php

declare(strict_types=1);

namespace Nimbus\Tests\Notifications;

use Nimbus\Notifications\Http\CurlHttpClient;
use Nimbus\Notifications\Http\HttpRequest;
use Nimbus\Notifications\Http\HttpTransportException;
use Nimbus\Tests\Notifications\Fixtures\LocalHttpServer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[CoversClass(CurlHttpClient::class)]
#[CoversClass(HttpRequest::class)]
#[RequiresPhpExtension('curl')]
final class CurlHttpClientTest extends TestCase
{
    private ?LocalHttpServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    public function testResolvePinsTheAddressForThatRequestOnly(): void
    {
        $this->server = new LocalHttpServer('127.0.0.1', '[::1]');
        $client = new CurlHttpClient();
        $port = $this->server->port;

        self::assertSame(200, $client->send(new HttpRequest('POST', "http://hooks.invalid:{$port}/close-v4", resolve: ['127.0.0.1']))->status);
        self::assertSame(200, $client->send(new HttpRequest('POST', "http://hooks.invalid:{$port}/close-v6", resolve: ['::1']))->status);
        try {
            $client->send(new HttpRequest('POST', "http://hooks.invalid:{$port}/unpinned"));
            self::fail('A pin must not outlive its request.');
        } catch (HttpTransportException $failure) {
            self::assertStringContainsString('resolve', $failure->getMessage());
        }

        self::assertSame(['127.0.0.1 POST /close-v4', '[::1] POST /close-v6'], $this->server->requests());
    }

    public function testAPinnedRequestNeitherReusesNorLeavesAConnection(): void
    {
        $this->server = new LocalHttpServer('127.0.0.1', '127.0.0.2');
        $client = new CurlHttpClient();
        $url = "http://hooks.invalid:{$this->server->port}";

        // The server keeps these connections alive: only the client decides whether one is reused.
        foreach ([['127.0.0.1', '/first'], ['127.0.0.2', '/moved'], ['127.0.0.2', '/again'], ['127.0.0.1', '/back']] as [$address, $path]) {
            self::assertSame(200, $client->send(new HttpRequest('POST', $url . $path, resolve: [$address]))->status);
        }
        self::assertSame(
            ['127.0.0.1 POST /first', '127.0.0.2 POST /moved', '127.0.0.2 POST /again', '127.0.0.1 POST /back'],
            $this->server->requests(),
        );
        try {
            $client->send(new HttpRequest('POST', "{$url}/unpinned"));
            self::fail('An unpinned request must not inherit the connection of a pinned one.');
        } catch (HttpTransportException $failure) {
            self::assertStringContainsString('resolve', $failure->getMessage());
        }
        self::assertCount(4, $this->server->requests());
    }

    public function testResolveIsUnusedWhenTheHostIsAnAddress(): void
    {
        $this->server = new LocalHttpServer('127.0.0.1');

        $response = (new CurlHttpClient())->send(
            new HttpRequest('POST', "http://127.0.0.1:{$this->server->port}/literal", resolve: ['127.0.0.2']),
        );

        self::assertSame(200, $response->status);
        self::assertSame(['127.0.0.1 POST /literal'], $this->server->requests());
    }

    public function testResolveEntriesMustBeAddresses(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new HttpRequest('POST', 'https://hooks.example.test', resolve: ['hooks.example.test']);
    }
}
