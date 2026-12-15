<?php

declare(strict_types=1);

namespace Nimbus\Tests\Notifications;

use Nimbus\Jobs\JobRunResult;
use Nimbus\Jobs\JobWorker;
use Nimbus\Jobs\MemoryJobDispatcher;
use Nimbus\Notifications\Http\HttpRequest;
use Nimbus\Notifications\Http\HttpResponse;
use Nimbus\Notifications\Http\HttpTransportException;
use Nimbus\Notifications\NotificationDeliveryException;
use Nimbus\Notifications\NotificationSender;
use Nimbus\Notifications\Notifier;
use Nimbus\Notifications\Push\ApnsProvider;
use Nimbus\Notifications\Push\FcmProvider;
use Nimbus\Notifications\Push\JsonWebToken;
use Nimbus\Notifications\Push\PushChannel;
use Nimbus\Notifications\Push\PushMessage;
use Nimbus\Notifications\Push\PushOutcome;
use Nimbus\Notifications\Push\PushTarget;
use Nimbus\Notifications\SendNotificationHandler;
use Nimbus\Notifications\SendNotificationJob;
use Nimbus\Tests\Notifications\Fixtures\FakeHttpClient;
use Nimbus\Tests\Notifications\Fixtures\InvoicePaid;
use Nimbus\Tests\Notifications\Fixtures\PushInvoicePaid;
use Nimbus\Tests\Notifications\Fixtures\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PushChannel::class)]
#[CoversClass(PushMessage::class)]
#[CoversClass(PushTarget::class)]
#[CoversClass(FcmProvider::class)]
#[CoversClass(ApnsProvider::class)]
#[CoversClass(JsonWebToken::class)]
final class PushChannelTest extends TestCase
{
    private const string APNS_TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private static ?string $rsaKey = null;
    private static ?string $ecKey = null;

    public function testFcmExchangesAServiceAccountJwtOnceAndSendsV1Messages(): void
    {
        $http = new FakeHttpClient([
            new HttpResponse(200, [], '{"access_token":"ya29.token","expires_in":3599}'),
            new HttpResponse(200, [], '{"name":"projects/demo/messages/1"}'),
            new HttpResponse(200, [], '{"name":"projects/demo/messages/2"}'),
        ]);
        $now = 1_800_000_000;
        $fcm = new FcmProvider(self::serviceAccount(), $http, clock: static fn (): int => $now);
        $message = PushMessage::make('Hi', 'There')->data(['id' => 7, 'ok' => true])->badge(3)->collapseKey('inbox');

        self::assertSame(PushOutcome::Delivered, $fcm->send($message, 'token-1'));
        self::assertSame(PushOutcome::Delivered, $fcm->send($message, 'token-2'));

        self::assertCount(3, $http->requests);
        $oauth = $http->requests[0];
        self::assertSame('https://oauth2.googleapis.com/token', $oauth->url);
        parse_str($oauth->body, $form);
        self::assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $form['grant_type']);
        self::assertIsString($form['assertion']);
        [$header, $claims, $signature] = explode('.', $form['assertion']);
        self::assertSame(1, openssl_verify("{$header}.{$claims}", self::base64UrlDecode($signature), self::publicKey(self::rsaKey()), OPENSSL_ALGO_SHA256));
        $claims = json_decode(self::base64UrlDecode($claims), true);
        self::assertIsArray($claims);
        self::assertSame('push@demo.iam.gserviceaccount.com', $claims['iss']);
        self::assertSame('https://www.googleapis.com/auth/firebase.messaging', $claims['scope']);
        self::assertSame($now + 3_600, $claims['exp']);

        $send = $http->requests[1];
        self::assertSame('https://fcm.googleapis.com/v1/projects/demo/messages:send', $send->url);
        self::assertSame('Bearer ya29.token', $send->headers['Authorization']);
        self::assertSame([
            'message' => [
                'token' => 'token-1',
                'notification' => ['title' => 'Hi', 'body' => 'There'],
                'data' => ['id' => '7', 'ok' => 'true'],
                'android' => ['priority' => 'HIGH', 'collapse_key' => 'inbox'],
                'apns' => ['payload' => ['aps' => ['badge' => 3]]],
            ],
        ], json_decode($send->body, true));
        self::assertSame('Bearer ya29.token', $http->requests[2]->headers['Authorization']);
    }

    public function testFcmMapsUnregisteredTokensAndRetryableErrors(): void
    {
        $http = new FakeHttpClient([
            new HttpResponse(200, [], '{"access_token":"t","expires_in":3599}'),
            new HttpResponse(404, [], '{"error":{"status":"NOT_FOUND","details":[{"errorCode":"UNREGISTERED"}]}}'),
            new HttpResponse(503, [], '{"error":{"status":"UNAVAILABLE"}}'),
            new HttpResponse(400, [], '{"error":{"status":"INVALID_ARGUMENT"}}'),
        ]);
        $fcm = new FcmProvider(self::serviceAccount(), $http);
        $message = PushMessage::make('a', 'b');

        self::assertSame(PushOutcome::InvalidToken, $fcm->send($message, 'gone'));
        foreach ([true, false] as $retryable) {
            try {
                $fcm->send($message, 'x');
                self::fail('Expected a delivery failure.');
            } catch (NotificationDeliveryException $failure) {
                self::assertSame($retryable, $failure->retryable);
            }
        }
    }

    public function testApnsSignsAnEs256ProviderTokenAndPostsOverHttp2(): void
    {
        $http = new FakeHttpClient([new HttpResponse(200), new HttpResponse(200)]);
        $now = 1_800_000_000;
        $apns = new ApnsProvider('TEAM123456', 'KEY1234567', self::ecKey(), 'com.example.app', false, $http, clock: static function () use (&$now): int {
            return $now;
        });
        $message = PushMessage::make('Hi', 'There')->sound()->ttl(60)->collapseKey('c')->data(['deep' => 'link']);

        self::assertSame(PushOutcome::Delivered, $apns->send($message, self::APNS_TOKEN));
        $now += 60;
        $apns->send($message, self::APNS_TOKEN);

        $request = $http->requests[0];
        self::assertTrue($request->http2);
        self::assertSame('https://api.sandbox.push.apple.com/3/device/' . self::APNS_TOKEN, $request->url);
        self::assertSame('com.example.app', $request->headers['apns-topic']);
        self::assertSame('alert', $request->headers['apns-push-type']);
        self::assertSame('10', $request->headers['apns-priority']);
        self::assertSame((string) ($now - 60 + 60), $request->headers['apns-expiration']);
        self::assertSame('c', $request->headers['apns-collapse-id']);
        self::assertSame(
            ['aps' => ['alert' => ['title' => 'Hi', 'body' => 'There'], 'sound' => 'default'], 'deep' => 'link'],
            json_decode($request->body, true),
        );
        self::assertSame($request->headers['authorization'], $http->requests[1]->headers['authorization'], 'token reused');
        $jwt = substr($request->headers['authorization'], 7);
        [$header, $claims, $signature] = explode('.', $jwt);
        self::assertSame(['alg' => 'ES256', 'typ' => 'JWT', 'kid' => 'KEY1234567'], json_decode(self::base64UrlDecode($header), true));
        self::assertSame(['iss' => 'TEAM123456', 'iat' => 1_800_000_000], json_decode(self::base64UrlDecode($claims), true));
        $raw = self::base64UrlDecode($signature);
        self::assertSame(64, strlen($raw));
        self::assertSame(1, openssl_verify("{$header}.{$claims}", self::rawToDer($raw), self::publicKey(self::ecKey()), OPENSSL_ALGO_SHA256));
    }

    public function testApnsMapsInvalidTokensAndExpiredProviderTokens(): void
    {
        $http = new FakeHttpClient([
            new HttpResponse(410, [], '{"reason":"Unregistered"}'),
            new HttpResponse(400, [], '{"reason":"BadDeviceToken"}'),
            new HttpResponse(403, [], '{"reason":"ExpiredProviderToken"}'),
            new HttpResponse(400, [], '{"reason":"PayloadTooLarge"}'),
        ]);
        $apns = new ApnsProvider('TEAM123456', 'KEY1234567', self::ecKey(), 'com.example.app', true, $http);
        $message = PushMessage::make('a')->silent();

        $outcomes = [];
        foreach ([self::APNS_TOKEN, self::APNS_TOKEN, 'not-hex'] as $token) {
            $outcomes[] = $apns->send($message, $token);
        }
        self::assertSame(array_fill(0, 3, PushOutcome::InvalidToken), $outcomes);
        foreach ([true, false] as $retryable) {
            try {
                $apns->send($message, self::APNS_TOKEN);
                self::fail('Expected a delivery failure.');
            } catch (NotificationDeliveryException $failure) {
                self::assertSame($retryable, $failure->retryable);
            }
        }
        self::assertSame('background', $http->requests[0]->headers['apns-push-type']);
        self::assertSame('5', $http->requests[0]->headers['apns-priority']);
        self::assertSame(['aps' => ['content-available' => 1]], json_decode($http->requests[0]->body, true));
    }

    public function testTheChannelFansOutToEveryDeviceAndReportsInvalidTokens(): void
    {
        $fcmHttp = new FakeHttpClient([
            new HttpResponse(200, [], '{"access_token":"t","expires_in":3599}'),
            new HttpResponse(200),
            new HttpResponse(404, [], '{"error":{"details":[{"errorCode":"UNREGISTERED"}]}}'),
        ]);
        $apnsHttp = new FakeHttpClient([new HttpTransportException('timeout')]);
        $invalid = [];
        $channel = new PushChannel(
            new FcmProvider(self::serviceAccount(), $fcmHttp),
            new ApnsProvider('TEAM123456', 'KEY1234567', self::ecKey(), 'com.example.app', true, $apnsHttp),
            static function (PushTarget $target) use (&$invalid): void {
                $invalid[] = $target->toString();
            },
        );
        $user = new User(1, devices: ['fcm:android-1', 'apns:' . self::APNS_TOKEN, 'fcm:android-old']);

        try {
            (new NotificationSender(['push' => $channel]))->send($user, new PushInvoicePaid(1, ['push']));
            self::fail('Expected the APNs timeout to fail the delivery.');
        } catch (NotificationDeliveryException $failure) {
            self::assertTrue($failure->retryable);
        }

        self::assertSame(['fcm:android-old'], $invalid);
        self::assertCount(3, $fcmHttp->requests);
        self::assertCount(1, $apnsHttp->requests);
    }

    public function testQueuedPushesGetOneJobPerDeviceSoARetryDoesNotRepeatTheOthers(): void
    {
        // Card #777: device b answers 503 once and device gone is unregistered. With one job
        // for all devices, the retry pushed a and c again and reported gone twice.
        $failOnce = ['dev-b' => 1];
        $responses = ['dev-gone' => new HttpResponse(404, [], '{"error":{"details":[{"errorCode":"UNREGISTERED"}]}}')];
        [$sender, $delivered, $invalid] = self::fcmDevices($failOnce, $responses);
        $queue = new MemoryJobDispatcher();
        $user = new User(1, devices: ['fcm:dev-a', 'fcm:dev-b', 'fcm:dev-c', 'fcm:dev-gone']);

        $envelopes = (new Notifier($sender, $queue))->sendLater($user, new PushInvoicePaid(1));

        self::assertCount(4, $envelopes);
        self::assertSame([['fcm:dev-a'], ['fcm:dev-b'], ['fcm:dev-c'], ['fcm:dev-gone']], array_map(
            static fn ($envelope): mixed => $envelope->job instanceof SendNotificationJob ? $envelope->job->payload['targets'] : null,
            $envelopes,
        ));
        $ids = array_unique(array_map(static fn ($envelope): mixed => $envelope->job instanceof SendNotificationJob ? $envelope->job->payload['id'] : null, $envelopes));
        self::assertCount(1, $ids, 'Every part keeps the notification id.');
        $results = self::drain($queue, $sender);
        self::assertSame([2 => 4, 3 => 1], array_count_values(array_map(static fn (JobRunResult $result): int => $result->value, $results)));
        self::assertSame(['dev-a' => 1, 'dev-b' => 1, 'dev-c' => 1], $delivered->getArrayCopy());
        self::assertSame(['fcm:dev-gone'], $invalid->getArrayCopy());
        self::assertSame([], $queue->deadLetters());
    }

    public function testADeviceThatAlwaysFailsReachesTheDeadLetterAlone(): void
    {
        [$sender, $delivered] = self::fcmDevices(['dev-b' => PHP_INT_MAX]);
        $queue = new MemoryJobDispatcher();
        $user = new User(1, devices: ['fcm:dev-a', 'fcm:dev-b', 'fcm:dev-c']);

        (new Notifier($sender, $queue))->sendLater($user, new PushInvoicePaid(1));
        $results = self::drain($queue, $sender);

        // maximumAttempts() is 3: dev-b is retried twice, then dead-lettered.
        self::assertSame([2 => 2, 3 => 2, 4 => 1], array_count_values(array_map(static fn (JobRunResult $result): int => $result->value, $results)));
        self::assertSame(['dev-a' => 1, 'dev-c' => 1], $delivered->getArrayCopy());
        self::assertCount(1, $queue->deadLetters());
        $deadLetter = $queue->deadLetters()[0]->job;
        self::assertInstanceOf(SendNotificationJob::class, $deadLetter);
        self::assertSame(['fcm:dev-b'], $deadLetter->payload['targets']);
    }

    public function testAJobQueuedWithEveryDeviceIsStillDeliveredToAllOfThem(): void
    {
        // A job queued by an earlier version, before split(), carries every target.
        [$sender, $delivered, $invalid] = self::fcmDevices([], ['dev-gone' => new HttpResponse(404, [], '{"error":{"details":[{"errorCode":"UNREGISTERED"}]}}')]);
        $channel = $sender->get('push');
        $payload = $channel->prepare(new User(1, devices: ['fcm:dev-a', 'fcm:dev-c', 'fcm:dev-gone']), new PushInvoicePaid(1), 'n-1');
        self::assertIsArray($payload);

        $outcome = (new SendNotificationHandler($sender))->handle(new SendNotificationJob('push', $payload));

        self::assertSame('Complete', $outcome->name);
        self::assertSame(['dev-a' => 1, 'dev-c' => 1], $delivered->getArrayCopy());
        self::assertSame(['fcm:dev-gone'], $invalid->getArrayCopy());
    }

    public function testSplitKeepsTheMessageAndIdAndLeavesSingleOrInvalidPayloadsAlone(): void
    {
        $channel = new PushChannel(new FcmProvider(self::serviceAccount(), new FakeHttpClient()));
        $payload = $channel->prepare(new User(1, devices: ['fcm:a', 'apns:' . self::APNS_TOKEN]), new PushInvoicePaid(1), 'n-1');
        self::assertIsArray($payload);

        $parts = $channel->split($payload);

        self::assertSame([
            ['targets' => ['fcm:a'], 'id' => 'n-1', 'message' => $payload['message']],
            ['targets' => ['apns:' . self::APNS_TOKEN], 'id' => 'n-1', 'message' => $payload['message']],
        ], $parts);
        self::assertSame([$parts[0]], $channel->split($parts[0]));
        self::assertSame([['targets' => 'fcm:a']], $channel->split(['targets' => 'fcm:a']));
    }

    public function testANotificationWithoutToPushIsNotRenderable(): void
    {
        $channel = new PushChannel(new FcmProvider(self::serviceAccount(), new FakeHttpClient()));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('does not implement toPush()');
        $channel->prepare(new User(1, devices: ['fcm:android-1']), new InvoicePaid(1, ['push']), 'id');
    }

    public function testUsersWithoutDevicesAreSkipped(): void
    {
        $channel = new PushChannel(new FcmProvider(self::serviceAccount(), new FakeHttpClient()));

        self::assertNull($channel->prepare(new User(1), new PushInvoicePaid(1, ['push']), 'id'));
        $this->expectException(\InvalidArgumentException::class);
        PushTarget::parse('gcm:abc');
    }

    /**
     * A sender whose FCM answers per token: 503 while `$failures[token]` lasts, then
     * `$responses[token]` or 200. Returns the sender, the 200 answers per token and the
     * tokens reported to `onInvalidToken`.
     *
     * @param array<string, int> $failures
     * @param array<string, HttpResponse> $responses
     * @return array{NotificationSender, \ArrayObject<string, int>, \ArrayObject<int, string>}
     */
    private static function fcmDevices(array $failures, array $responses = []): array
    {
        /** @var \ArrayObject<string, int> $delivered */
        $delivered = new \ArrayObject();
        $answer = static function (HttpRequest $request) use (&$failures, $responses, $delivered): HttpResponse {
            if (str_contains($request->url, 'oauth2')) {
                return new HttpResponse(200, [], '{"access_token":"t","expires_in":3599}');
            }
            $body = json_decode($request->body, true);
            $token = is_array($body) && is_array($body['message'] ?? null) ? (string) ($body['message']['token'] ?? '') : '';
            if (($failures[$token] ?? 0) > 0) {
                $failures[$token]--;
                return new HttpResponse(503, [], '{"error":{"status":"UNAVAILABLE"}}');
            }
            if (isset($responses[$token])) {
                return $responses[$token];
            }
            $delivered[$token] = ($delivered[$token] ?? 0) + 1;
            return new HttpResponse(200, [], '{"name":"projects/demo/messages/1"}');
        };
        $http = new FakeHttpClient(array_fill(0, 64, $answer));
        /** @var \ArrayObject<int, string> $invalid */
        $invalid = new \ArrayObject();
        $channel = new PushChannel(
            new FcmProvider(self::serviceAccount(), $http),
            onInvalidToken: static function (PushTarget $target) use ($invalid): void {
                $invalid->append($target->toString());
            },
        );
        return [new NotificationSender(['push' => $channel]), $delivered, $invalid];
    }

    /** @return list<JobRunResult> */
    private static function drain(MemoryJobDispatcher $queue, NotificationSender $sender): array
    {
        $worker = new JobWorker($queue, new SendNotificationHandler($sender), retryDelaySeconds: 0);
        $results = [];
        while (($result = $worker->runOne(time())) !== JobRunResult::Idle) {
            $results[] = $result;
            self::assertLessThan(20, count($results), 'The queue drains.');
        }
        return $results;
    }


    /** @return array<string, string> */
    private static function serviceAccount(): array
    {
        return [
            'type' => 'service_account',
            'project_id' => 'demo',
            'client_email' => 'push@demo.iam.gserviceaccount.com',
            'private_key' => self::rsaKey(),
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ];
    }

    private static function rsaKey(): string
    {
        return self::$rsaKey ??= self::export(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    }

    private static function ecKey(): string
    {
        return self::$ecKey ??= self::export(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    }

    /** @param array<string, int|string> $options */
    private static function export(array $options): string
    {
        $key = openssl_pkey_new($options);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $pem));
        self::assertIsString($pem);
        return $pem;
    }

    private static function publicKey(string $privatePem): string
    {
        $key = openssl_pkey_get_private($privatePem);
        self::assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::assertIsString($details['key']);
        return $details['key'];
    }

    private static function base64UrlDecode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }

    private static function rawToDer(string $raw): string
    {
        $integer = static function (string $bytes): string {
            $bytes = ltrim($bytes, "\0");
            if ($bytes === '' || ord($bytes[0]) & 0x80) {
                $bytes = "\0" . $bytes;
            }
            return "\x02" . chr(strlen($bytes)) . $bytes;
        };
        $sequence = $integer(substr($raw, 0, 32)) . $integer(substr($raw, 32));
        return "\x30" . chr(strlen($sequence)) . $sequence;
    }
}
