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
