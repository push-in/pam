<?php

declare(strict_types=1);

namespace Nimbus\Tests\Notifications;

use Nimbus\Notifications\Http\HttpRequest;
use Nimbus\Notifications\Notifiable;
use Nimbus\Notifications\Notification;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(HttpRequest::class)]
#[CoversClass(Notification::class)]
final class HttpRequestTest extends TestCase
{
    /** @return iterable<string, array{string, string, array<string, string>, string}> */
    public static function invalidRequests(): iterable
    {
        $url = 'https://hooks.example.test/in';
        yield 'CRLF in a header value' => ['POST', $url, ['X-Event' => "paid\r\nX-Injected: yes"], 'HTTP header is invalid.'];
        yield 'LF in a header value' => ['POST', $url, ['X-Event' => "paid\nX-Injected: yes"], 'HTTP header is invalid.'];
        yield 'CR in a header value' => ['POST', $url, ['X-Event' => "paid\rX-Injected: yes"], 'HTTP header is invalid.'];
        yield 'NUL in a header value' => ['POST', $url, ['X-Event' => "paid\0tail"], 'HTTP header is invalid.'];
        yield 'colon in a header name' => ['POST', $url, ['X-Event: a' => 'b'], 'HTTP header is invalid.'];
        yield 'line break in a header name' => ['POST', $url, ["X-Event\r\nX-Injected" => 'yes'], 'HTTP header is invalid.'];
        yield 'empty header name' => ['POST', $url, ['' => 'x'], 'HTTP header is invalid.'];
        yield 'space in the method' => ['POST / HTTP/1.1', $url, [], 'HTTP method is invalid.'];
        yield 'line break in the method' => ["POST\r\nX-Injected: yes", $url, [], 'HTTP method is invalid.'];
        yield 'empty method' => ['', $url, [], 'HTTP method is invalid.'];
        yield 'CRLF in the URL' => ['POST', "{$url}\r\nX-Injected: yes", [], 'HTTP URL is invalid.'];
        yield 'NUL in the URL' => ['POST', "{$url}\0", [], 'HTTP URL is invalid.'];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('invalidRequests')]
    public function testARequestThatWouldWriteSomethingElseToTheWireIsRefused(string $method, string $url, array $headers, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        new HttpRequest($method, $url, $headers);
    }

    public function testValidRequestsAreKeptAsGiven(): void
    {
        $headers = ['Content-Type' => 'application/json', 'apns-push-type' => 'alert', 'X-Empty' => '', 'Authorization' => "Bearer a.b-c_d~e+f/g=", 'X-Tab' => "a\tb", 'X-Utf8' => 'café'];
        $request = new HttpRequest('PATCH', 'https://api.example.test/v1/items/a%20b?q=1#f', $headers, '{}', 1.0, true, ['127.0.0.1']);

        self::assertSame('PATCH', $request->method);
        self::assertSame($headers, $request->headers);
        self::assertSame('https://api.example.test/v1/items/a%20b?q=1#f', $request->url);
    }

    public function testWithHeaderReturnsACopyThatKeepsEveryOtherField(): void
    {
        $request = new HttpRequest('PUT', 'https://hooks.example.test/in', ['Content-Type' => 'application/json', 'X-Keep' => 'a'], '{"a":1}', 2.5, true, ['192.0.2.10', '2001:db8::1']);

        $copy = $request->withHeader('traceparent', '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01');

        self::assertNotSame($request, $copy);
        self::assertSame(['Content-Type' => 'application/json', 'X-Keep' => 'a'], $request->headers);
        self::assertSame(['Content-Type' => 'application/json', 'X-Keep' => 'a', 'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'], $copy->headers);
        // Every constructor field but the headers: a field added later must reach the copy too.
        $fields = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), (new \ReflectionMethod(HttpRequest::class, '__construct'))->getParameters());
        self::assertSame(['method', 'url', 'headers', 'body', 'timeout', 'http2', 'resolve'], $fields, 'HttpRequest gained a field: copy it in withHeader() and add it here.');
        foreach (array_diff($fields, ['headers']) as $field) {
            self::assertSame($request->{$field}, $copy->{$field}, $field);
        }
    }

    public function testWithHeaderReplacesTheSameNameInAnyCase(): void
    {
        $request = new HttpRequest('POST', 'https://hooks.example.test/in', ['Content-Type' => 'text/plain', 'Traceparent' => 'stale', 'X-Keep' => 'a']);

        self::assertSame(['Content-Type' => 'text/plain', 'X-Keep' => 'a', 'traceparent' => 'fresh'], $request->withHeader('traceparent', 'fresh')->headers);
        self::assertSame(['Traceparent' => 'stale', 'X-Keep' => 'a', 'content-type' => 'application/json'], $request->withHeader('content-type', 'application/json')->headers);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidHeaders(): iterable
    {
        yield 'CRLF in the value' => ['X-Event', "paid\r\nX-Injected: yes"];
        yield 'LF in the value' => ['X-Event', "paid\nX-Injected: yes"];
        yield 'NUL in the value' => ['X-Event', "paid\0tail"];
        yield 'colon in the name' => ['X-Event: a', 'b'];
        yield 'line break in the name' => ["X-Event\r\nX-Injected", 'yes'];
        yield 'empty name' => ['', 'x'];
    }

    #[DataProvider('invalidHeaders')]
    public function testWithHeaderRefusesWhatTheConstructorRefuses(string $name, string $value): void
    {
        $request = new HttpRequest('POST', 'https://hooks.example.test/in', ['X-Keep' => 'a']);

        try {
            $request->withHeader($name, $value);
            self::fail('withHeader() accepted an invalid header.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame('HTTP header is invalid.', $error->getMessage());
        }
        self::assertSame(['X-Keep' => 'a'], $request->headers);
    }

    public function testTheTypeOfAnAnonymousNotificationHoldsNoNulNorPath(): void
    {
        $notification = new class () extends Notification {
            public function via(Notifiable $notifiable): array
            {
                return [];
            }
        };

        self::assertSame(Notification::class . '@anonymous', $notification->type());
        self::assertSame(self::class, (new class () extends Notification {
            public function via(Notifiable $notifiable): array
            {
                return [];
            }

            public function type(): string
            {
                return HttpRequestTest::class;
            }
        })->type());
    }
}
