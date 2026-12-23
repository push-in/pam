<?php

declare(strict_types=1);

namespace Nimbus\Tests\Notifications;

use Nimbus\Notifications\Http\CurlHttpClient;
use Nimbus\Notifications\Http\HttpResponse;
use Nimbus\Notifications\Http\HttpTransportException;
use Nimbus\Notifications\Http\PamHttpClient;
use Nimbus\Notifications\NotificationDeliveryException;
use Nimbus\Notifications\NotificationSender;
use Nimbus\Notifications\Webhook\WebhookChannel;
use Nimbus\Notifications\Webhook\WebhookMessage;
use Nimbus\Notifications\Webhook\WebhookSignature;
use Nimbus\Tests\Notifications\Fixtures\FakeHttpClient;
use Nimbus\Tests\Notifications\Fixtures\InvoicePaid;
use Nimbus\Tests\Notifications\Fixtures\LocalHttpServer;
use Nimbus\Tests\Notifications\Fixtures\WebhookInvoicePaid;
use Nimbus\Tests\Notifications\Fixtures\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[CoversClass(WebhookChannel::class)]
#[CoversClass(WebhookMessage::class)]
#[CoversClass(WebhookSignature::class)]
final class WebhookChannelTest extends TestCase
{
    /** A public address (example.com) standing in for DNS, so no test depends on the network. */
    private const string PUBLIC_ADDRESS = '93.184.215.14';

    private ?LocalHttpServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    /** @return \Closure(string): list<string> */
    private static function publicDns(): \Closure
    {
        return static fn (string $host): array => [self::PUBLIC_ADDRESS];
    }

    public function testItPostsSignedJson(): void
    {
        $http = new FakeHttpClient([new HttpResponse(204)]);
        $channel = new WebhookChannel('whsec_test', $http, timeout: 3.0, clock: static fn (): int => 1_800_000_000, resolver: self::publicDns());

        (new NotificationSender(['webhook' => $channel]))
            ->send(new User(1, webhookUrl: 'https://hooks.example.test/in'), new WebhookInvoicePaid(990, ['webhook']));

        $request = $http->requests[0];
        self::assertSame('POST', $request->method);
        self::assertSame('https://hooks.example.test/in', $request->url);
        self::assertSame([self::PUBLIC_ADDRESS], $request->resolve);
        self::assertSame(3.0, $request->timeout);
        self::assertSame('invoice.paid', $request->headers['Nimbus-Event']);
        $body = json_decode($request->body, true);
        self::assertIsArray($body);
        self::assertSame($body['id'], $request->headers['Nimbus-Delivery']);
        self::assertSame('invoice.paid', $body['event']);
        self::assertSame('2027-01-15T08:00:00Z', $body['created_at']);
        self::assertSame(['amount_in_cents' => 990], $body['data']);
        $signature = $request->headers[WebhookSignature::HEADER];
        self::assertStringStartsWith('t=1800000000,v1=', $signature);
        self::assertTrue(WebhookSignature::verify($signature, $request->body, 'whsec_test', now: 1_800_000_100));
        self::assertFalse(WebhookSignature::verify($signature, $request->body, 'other', now: 1_800_000_100));
        self::assertFalse(WebhookSignature::verify($signature, $request->body . ' ', 'whsec_test', now: 1_800_000_100));
        self::assertFalse(WebhookSignature::verify($signature, $request->body, 'whsec_test', now: 1_800_001_000));
    }

    /** @return iterable<string, array{HttpResponse|HttpTransportException, bool, string, ?int}> */
    public static function failures(): iterable
    {
        yield 'timeout' => [new HttpTransportException('timeout'), true, 'Webhook delivery failed.', null];
        yield '429' => [new HttpResponse(429), true, 'Webhook endpoint rejected the delivery.', 429];
        yield '503' => [new HttpResponse(503), true, 'Webhook endpoint rejected the delivery.', 503];
        yield '410' => [new HttpResponse(410), false, 'Webhook endpoint rejected the delivery.', 410];
        yield '302' => [new HttpResponse(302), false, 'Webhook endpoint rejected the delivery.', 302];
    }

    #[DataProvider('failures')]
    public function testFailuresAreClassifiedForTheQueue(HttpResponse|HttpTransportException $response, bool $retryable, string $message, ?int $status): void
    {
        $channel = new WebhookChannel('secret', new FakeHttpClient([$response]), resolver: self::publicDns());

        try {
            $channel->deliver(['url' => 'https://hooks.example.test', 'id' => 'i', 'event' => 'e', 'headers' => []]);
            self::fail('Expected a delivery failure.');
        } catch (NotificationDeliveryException $failure) {
            self::assertSame($retryable, $failure->retryable);
            self::assertSame($message, $failure->getMessage());
            self::assertSame($status, $failure->status);
        }
    }

    /** @return iterable<string, array{string, list<string>|null}> URL ({port} is the test server's) and DNS answer (null: the real lookup). */
    public static function nonPublicDestinations(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1:{port}/in', []];
        yield 'IPv6 loopback' => ['http://[::1]:{port}/in', []];
        yield 'private network' => ['http://10.0.0.1:{port}/in', []];
        yield 'cloud metadata' => ['http://169.254.169.254/latest/meta-data/', []];
        yield 'CGNAT' => ['http://100.64.0.1:{port}/in', []];
        yield 'IPv4-mapped loopback' => ['http://[::ffff:127.0.0.1]:{port}/in', []];
        yield 'unspecified' => ['http://0.0.0.0:{port}/in', []];
        yield 'NAT64 of loopback' => ['http://[64:ff9b::7f00:1]:{port}/in', []];
        yield 'public AAAA, private A' => ['http://split.example.test:{port}/in', ['2606:4700::1111', '10.0.0.5']];
        yield 'one private address among public ones' => ['http://mixed.example.test:{port}/in', [self::PUBLIC_ADDRESS, '127.0.0.1']];
        yield 'localhost from /etc/hosts' => ['http://localhost:{port}/in', null];
        yield 'short IPv4' => ['http://127.1:{port}/in', []];
        yield 'octal IPv4' => ['http://0177.0.0.1:{port}/in', []];
        yield 'hexadecimal IPv4' => ['http://0x7f.1:{port}/in', []];
        yield 'decimal IPv4' => ['http://2130706433:{port}/in', []];
    }

    /** @param list<string>|null $dns */
    #[DataProvider('nonPublicDestinations')]
    #[RequiresPhpExtension('curl')]
    public function testNonPublicDestinationsAreRefusedWithoutAConnection(string $url, ?array $dns): void
    {
        $this->server = new LocalHttpServer('127.0.0.1', '[::1]');
        $lookups = [];
        $channel = new WebhookChannel('secret', resolver: $dns === null ? null : static function (string $host) use ($dns, &$lookups): array {
            $lookups[] = $host;
            return $dns;
        });

        try {
            $channel->deliver(['url' => str_replace('{port}', (string) $this->server->port, $url), 'id' => 'i', 'event' => 'e', 'headers' => []]);
            self::fail('Expected the destination to be refused.');
        } catch (NotificationDeliveryException $failure) {
            self::assertSame('Webhook destination is not a public address.', $failure->getMessage());
            self::assertFalse($failure->retryable);
        }

        self::assertSame([], $this->server->requests());
        if ($dns === []) {
            self::assertSame([], $lookups, 'A host that is or reads as an IP address needs no DNS.');
        }
    }

    #[RequiresPhpExtension('curl')]
    public function testInsidePamTheDefaultTransportIsTheRuntimeClientWhenItPins(): void
    {
        // board #447: the runtime client connects to the checked addresses (connectTo) without
        // blocking the worker, so it replaces curl. The runtime stubs of these tests are PAM's
        // current client; on a runtime that cannot pin, PamHttpClient hands pinned requests to curl.
        self::assertTrue(class_exists('Pam\Internal\Runtime', false));
        // nimbus 0.8.19 and earlier, which ^0.8.14 allows (the lowest job of php-packages.yml),
        // have no pinsAddresses(): curl keeps delivering the requests to checked addresses.
        $nimbusPins = method_exists(PamHttpClient::class, 'pinsAddresses');
        if ($nimbusPins) {
            self::assertTrue(PamHttpClient::pinsAddresses());
        }

        foreach ([false, true] as $allowPrivateNetworks) {
            $channel = new WebhookChannel('secret', allowPrivateNetworks: $allowPrivateNetworks);
            $transport = (new \ReflectionProperty(WebhookChannel::class, 'http'))->getValue($channel);
            self::assertInstanceOf($nimbusPins || $allowPrivateNetworks ? PamHttpClient::class : CurlHttpClient::class, $transport);
        }
    }

    #[RequiresPhpExtension('curl')]
    public function testAllowPrivateNetworksDeliversToLoopback(): void
    {
        $this->server = new LocalHttpServer('127.0.0.1');
        $channel = new WebhookChannel('secret', new CurlHttpClient(), allowPrivateNetworks: true);

        $channel->deliver(['url' => "http://127.0.0.1:{$this->server->port}/in", 'id' => 'i', 'event' => 'e', 'headers' => []]);

        self::assertSame(['127.0.0.1 POST /in'], $this->server->requests());
    }

    /** Application headers that clash, in any case, with the channel's or the transport's (#628). */
    private const array CLASHING_HEADERS = [
        'content-type' => 'text/plain',
        'nimbus-signature' => 't=1,v1=forged',
        'NIMBUS-EVENT' => 'forged.event',
        'nimbus-delivery' => 'forged-id',
        'user-agent' => 'Forged/1',
        'Content-Length' => '1',
        'host' => 'forged.example',
        'transfer-encoding' => 'chunked',
        'connection' => 'close',
        'X-Tenant' => 'acme',
    ];

    public function testApplicationHeadersNeverDoubleOrReplaceTheChannelsWhateverTheirCase(): void
    {
        $http = new FakeHttpClient([new HttpResponse(204)]);
        $channel = new WebhookChannel('whsec_test', $http, clock: static fn (): int => 1_800_000_000, resolver: self::publicDns());

        $channel->deliver(['url' => 'https://hooks.example.test/in', 'id' => 'd1', 'event' => 'invoice.paid', 'headers' => self::CLASHING_HEADERS]);

        $headers = $http->requests[0]->headers;
        self::assertSame(
            ['content-type', 'user-agent', 'nimbus-event', 'nimbus-delivery', 'nimbus-signature', 'x-tenant'],
            array_map(strtolower(...), array_keys($headers)),
        );
        self::assertSame('application/json', $headers['Content-Type']);
        self::assertSame('Nimbus-Webhook/1', $headers['User-Agent']);
        self::assertSame('invoice.paid', $headers['Nimbus-Event']);
        self::assertSame('d1', $headers['Nimbus-Delivery']);
        self::assertTrue(WebhookSignature::verify($headers[WebhookSignature::HEADER], $http->requests[0]->body, 'whsec_test', now: 1_800_000_000));
        // A header that clashes with nothing keeps the application's case.
        self::assertSame('acme', $headers['X-Tenant']);
    }

    public function testAQueuedPayloadWithTheSameHeaderTwiceSendsTheFirst(): void
    {
        $http = new FakeHttpClient([new HttpResponse(204)]);
        $channel = new WebhookChannel('secret', $http, resolver: self::publicDns());

        $channel->deliver(['url' => 'https://hooks.example.test/in', 'id' => 'd', 'event' => 'e', 'headers' => ['X-Tenant' => 'a', 'x-tenant' => 'b']]);

        self::assertSame('a', $http->requests[0]->headers['X-Tenant']);
        self::assertArrayNotHasKey('x-tenant', $http->requests[0]->headers);
    }

    public function testAHeaderSetAgainInAnotherCaseReplacesTheFirst(): void
    {
        $message = WebhookMessage::make()->header('X-Tenant', 'a')->header('x-request', 'r')->header('x-tenant', 'b');

        self::assertSame(['x-request' => 'r', 'x-tenant' => 'b'], $message->toArray()['headers']);
    }

    #[RequiresPhpExtension('curl')]
    public function testOnTheWireEachChannelHeaderGoesOutOnceAndTheBodyWhole(): void
    {
        $output = (string) tempnam(sys_get_temp_dir(), 'nimbus-webhook-');
        $port = self::freePort();
        $server = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/raw-capture-server.php', $output, "tcp://127.0.0.1:{$port}"],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($server);
        try {
            $ready = fgets($pipes[1]);
            if ($ready !== "ready\n") {
                self::fail('The capture server did not start: ' . stream_get_contents($pipes[2]));
            }
            $channel = new WebhookChannel('whsec_test', new CurlHttpClient(), allowPrivateNetworks: true, clock: static fn (): int => 1_800_000_000);

            $channel->deliver(['url' => "http://127.0.0.1:{$port}/in", 'id' => 'd1', 'event' => 'invoice.paid', 'data' => ['amount' => 990], 'headers' => self::CLASHING_HEADERS]);

            self::assertSame(0, proc_close($server));
            $server = null;
            $captured = json_decode((string) file_get_contents($output), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($captured);
            self::assertIsString($captured['head']);
            self::assertIsString($captured['body']);
            $fields = [];
            foreach (array_slice(explode("\r\n", $captured['head']), 1) as $line) {
                [$name, $value] = explode(':', $line, 2);
                $fields[strtolower($name)][] = trim($value);
            }
            foreach (['content-type', 'user-agent', 'nimbus-event', 'nimbus-delivery', 'nimbus-signature', 'host', 'content-length'] as $name) {
                self::assertCount(1, $fields[$name] ?? [], "{$name}: " . $captured['head']);
            }
            self::assertSame(['application/json'], $fields['content-type']);
            self::assertSame(["127.0.0.1:{$port}"], $fields['host']);
            self::assertArrayNotHasKey('transfer-encoding', $fields);
            self::assertSame([(string) strlen($captured['body'])], $fields['content-length']);
            self::assertSame(['acme'], $fields['x-tenant']);
            self::assertSame(990, json_decode($captured['body'], true, flags: JSON_THROW_ON_ERROR)['data']['amount']);
            self::assertTrue(WebhookSignature::verify($fields['nimbus-signature'][0], $captured['body'], 'whsec_test', now: 1_800_000_000));
        } finally {
            if (is_resource($server)) {
                proc_terminate($server);
                proc_close($server);
            }
            @unlink($output);
        }
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    public function testTheRequestConnectsToTheAddressesThatWereChecked(): void
    {
        $answers = [[self::PUBLIC_ADDRESS, '2606:4700::1111'], ['127.0.0.1']];
        $lookups = 0;
        $http = new FakeHttpClient([new HttpResponse(204)]);
        $channel = new WebhookChannel('secret', $http, resolver: static function (string $host) use (&$answers, &$lookups): array {
            ++$lookups;
            return array_shift($answers) ?? [];
        });

        $channel->deliver(['url' => 'https://Hooks.Example.test.:8443/in?a=1#part', 'id' => 'i', 'event' => 'e', 'headers' => []]);

        self::assertSame(1, $lookups, 'The host is resolved once; a rebinding answer is never asked for.');
        self::assertSame([self::PUBLIC_ADDRESS, '2606:4700::1111'], $http->requests[0]->resolve);
        self::assertSame('https://Hooks.Example.test:8443/in?a=1', $http->requests[0]->url);
    }

    public function testAPublicIpv4BehindNat64IsDelivered(): void
    {
        $http = new FakeHttpClient([new HttpResponse(204)]);
        $channel = new WebhookChannel('secret', $http, resolver: static fn (string $host): array => ['64:ff9b::808:808']);

        $channel->deliver(['url' => 'https://ipv6-only.example.test/in', 'id' => 'i', 'event' => 'e', 'headers' => []]);

        self::assertSame(['64:ff9b::808:808'], $http->requests[0]->resolve);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function refusedUrls(): iterable
    {
        yield 'user info naming a public host' => ['http://hooks.example.test@127.0.0.1/in', 'Webhook URL is invalid.', false];
        yield 'backslash' => ['http://hooks.example.test\\@127.0.0.1/in', 'Webhook URL is invalid.', false];
        yield 'percent-encoded host' => ['http://%31%32%37.0.0.1/in', 'Webhook URL is invalid.', false];
        yield 'IPv6 zone' => ['http://[fe80::1%25eth0]/in', 'Webhook URL is invalid.', false];
        yield 'no address' => ['https://nxdomain.example.test/in', 'Webhook delivery failed.', true];
    }

    #[DataProvider('refusedUrls')]
    public function testUrlsThatCannotBeCheckedAreNotSent(string $url, string $message, bool $retryable): void
    {
        $http = new FakeHttpClient();
        $channel = new WebhookChannel('secret', $http, resolver: static fn (string $host): array => []);

        try {
            $channel->deliver(['url' => $url, 'id' => 'i', 'event' => 'e', 'headers' => []]);
            self::fail('Expected the URL to be refused.');
        } catch (NotificationDeliveryException $failure) {
            self::assertSame($message, $failure->getMessage());
            self::assertSame($retryable, $failure->retryable);
        }
        self::assertSame([], $http->requests);
    }

    #[RequiresPhpExtension('curl')]
    public function testARefusedConnectionAndATimeoutReadTheSame(): void
    {
        $this->server = new LocalHttpServer('127.0.0.1');
        $closed = new LocalHttpServer('127.0.0.1');
        $closedPort = $closed->port;
        $closed->stop();
        $channel = new WebhookChannel('secret', new CurlHttpClient(), timeout: 0.5, allowPrivateNetworks: true);
        $failures = [];

        foreach (["http://127.0.0.1:{$closedPort}/in", "http://127.0.0.1:{$this->server->port}/hang"] as $url) {
            try {
                $channel->deliver(['url' => $url, 'id' => 'i', 'event' => 'e', 'headers' => []]);
                self::fail('Expected a delivery failure.');
            } catch (NotificationDeliveryException $failure) {
                $failures[] = $failure;
            }
        }

        self::assertSame(['Webhook delivery failed.', 'Webhook delivery failed.'], array_map(static fn (\Throwable $failure): string => $failure->getMessage(), $failures));
        self::assertTrue($failures[0]->retryable && $failures[1]->retryable);
        $causes = array_map(static fn (NotificationDeliveryException $failure): string => (string) $failure->getPrevious()?->getMessage(), $failures);
        self::assertNotSame($causes[0], $causes[1], 'The cause stays available for the application log.');
    }

    public function testPayloadsCarryNoSecretAndPerUrlSecretsSign(): void
    {
        $http = new FakeHttpClient();
        $channel = new WebhookChannel('', $http, secretFor: static fn (string $url): string => 'secret-for-' . parse_url($url, PHP_URL_HOST), resolver: self::publicDns());
        $payload = $channel->prepare(new User(1, webhookUrl: 'https://a.example.test/x'), new WebhookInvoicePaid(1, ['webhook']), 'id-1');

        self::assertIsArray($payload);
        self::assertStringNotContainsString('secret', (string) json_encode($payload));
        $channel->deliver($payload);
        self::assertTrue(WebhookSignature::verify(
            $http->requests[0]->headers[WebhookSignature::HEADER],
            $http->requests[0]->body,
            'secret-for-a.example.test',
        ));
        self::assertNull($channel->prepare(new User(2), new WebhookInvoicePaid(1, ['webhook']), 'id-2'));
    }

    public function testANotificationWithoutToWebhookIsNotRenderable(): void
    {
        $channel = new WebhookChannel('secret', new FakeHttpClient());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('does not implement toWebhook()');
        $channel->prepare(new User(1, webhookUrl: 'https://a.example.test/x'), new InvoicePaid(1, ['webhook']), 'id');
    }

    public function testAnEventWithALineBreakOrNulIsRefused(): void
    {
        foreach (["invoice.paid\r\nX-Injected: yes", "invoice.paid\nX-Injected: yes", "invoice.paid\rX", "invoice.paid\0tail"] as $event) {
            try {
                WebhookMessage::make([])->event($event);
                self::fail('Expected the event to be refused: ' . json_encode($event));
            } catch (\InvalidArgumentException $failure) {
                self::assertSame('Webhook event is invalid.', $failure->getMessage());
            }
        }
        self::assertSame('invoice.paid', WebhookMessage::make([])->event('invoice.paid')->toArray()['event']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function queuedPayloadsWithALineBreak(): iterable
    {
        $payload = ['url' => 'https://hooks.example.test/in', 'id' => 'd1', 'event' => 'invoice.paid', 'headers' => []];
        yield 'event' => [['event' => "invoice.paid\r\nX-Injected: yes"] + $payload];
        yield 'event with NUL' => [['event' => "invoice.paid\0/srv/app/Notification.php"] + $payload];
        yield 'header value' => [['headers' => ['X-Tenant' => "acme\r\nX-Injected: yes"]] + $payload];
        yield 'header name' => [['headers' => ["X-Tenant\r\nX-Injected" => 'yes']] + $payload];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('queuedPayloadsWithALineBreak')]
    public function testAQueuedPayloadWithALineBreakIsDeadLetteredWithoutARequest(array $payload): void
    {
        $http = new FakeHttpClient([new HttpResponse(204)]);
        $channel = new WebhookChannel('secret', $http, resolver: self::publicDns());

        try {
            $channel->deliver($payload);
            self::fail('Expected the payload to be refused.');
        } catch (NotificationDeliveryException $failure) {
            self::assertSame('Webhook payload is invalid.', $failure->getMessage());
            self::assertFalse($failure->retryable);
        }
        self::assertSame([], $http->requests);
    }
}
