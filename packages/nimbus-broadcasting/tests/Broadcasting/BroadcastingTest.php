<?php

declare(strict_types=1);

namespace Nimbus\Tests\Broadcasting;

use Nimbus\App;
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\Principal;
use Nimbus\Broadcasting\BroadcastEvent;
use Nimbus\Broadcasting\BroadcastEventHook;
use Nimbus\Broadcasting\BroadcastFake;
use Nimbus\Broadcasting\BroadcastManager;
use Nimbus\Broadcasting\BroadcastingServiceProvider;
use Nimbus\Broadcasting\Channel;
use Nimbus\Broadcasting\PamSocketBroadcaster;
use Nimbus\Broadcasting\PresenceChannel;
use Nimbus\Broadcasting\PrivateChannel;
use Nimbus\Broadcasting\PusherBroadcaster;
use Nimbus\Broadcasting\RedisBroadcaster;
use Nimbus\Events\SyncEventDispatcher;
use Nimbus\Jobs\InvokableJobHandler;
use Nimbus\Jobs\JobCodec;
use Nimbus\Jobs\JobDispatcher;
use Nimbus\Jobs\QueueFake;
use Nimbus\Events\EventHooks;
use Nimbus\Http\HttpException;
use Nimbus\Redis\Connection;
use Nimbus\Testing\TestClient;
use Nimbus\Tests\Events\Fixtures\OrderStatusChanged;
use Nimbus\Tests\Events\Fixtures\PriceTicked;
use Nimbus\Tests\Support\TelemetryLog;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Pusher\Pusher;

#[CoversClass(BroadcastManager::class)]
#[CoversClass(BroadcastEvent::class)]
#[CoversClass(BroadcastEventHook::class)]
#[CoversClass(BroadcastingServiceProvider::class)]
#[CoversClass(BroadcastFake::class)]
#[CoversClass(Channel::class)]
#[CoversClass(PrivateChannel::class)]
#[CoversClass(PresenceChannel::class)]
#[CoversClass(PusherBroadcaster::class)]
#[CoversClass(RedisBroadcaster::class)]
#[CoversClass(PamSocketBroadcaster::class)]
final class BroadcastingTest extends TestCase
{
    public function testDispatchedEventsAreQueuedThenBroadcast(): void
    {
        $app = new App(discoverPackages: false);
        $container = $app->container();
        $fake = new BroadcastFake();
        $broadcasts = new BroadcastManager($fake);
        $queue = new QueueFake();
        $container->instance(BroadcastManager::class, $broadcasts)->instance(JobDispatcher::class, $queue);
        BroadcastEventHook::register($container);
        $events = new SyncEventDispatcher($container);

        $events->dispatch(new OrderStatusChanged(9, 'shipped', 'socket.1'));

        $fake->assertNothingBroadcast();
        [$job] = $queue->pushed(BroadcastEvent::class);
        self::assertSame(['private-orders.9', 'dashboard'], $job->channels);
        $codec = new JobCodec([BroadcastEvent::class]);
        (new InvokableJobHandler($container))->handle($codec->decode($codec->encode($job)));

        $fake->assertBroadcast('order.status', 'private-orders.9', static fn (array $payload): bool => $payload === ['orderId' => 9, 'status' => 'shipped']);
        self::assertSame('socket.1', $fake->broadcasts('order.status')[0]['except']);
    }

    public function testBroadcastNowSkipsTheQueueAndHonoursBroadcastWhen(): void
    {
        $container = (new App(discoverPackages: false))->container();
        $fake = new BroadcastFake();
        $queue = new QueueFake();
        $container->instance(BroadcastManager::class, new BroadcastManager($fake))->instance(JobDispatcher::class, $queue);
        BroadcastEventHook::register($container);
        $events = new SyncEventDispatcher($container);

        $events->dispatch(new PriceTicked(0.0));
        $events->dispatch(new PriceTicked(10.5));

        $queue->assertNothingPushed();
        self::assertCount(1, $fake->broadcasts());
        $fake->assertBroadcast(PriceTicked::class, 'prices', static fn (array $payload): bool => $payload === ['p' => 10.5]);
        $fake->assertNotBroadcast(PriceTicked::class, 'other');
    }

    public function testEventsAreBroadcastOnlyOnceTheHookIsRegistered(): void
    {
        $app = new App(discoverPackages: false);
        $container = $app->container();
        $fake = new BroadcastFake();
        $container->instance(BroadcastManager::class, new BroadcastManager($fake));
        $events = new SyncEventDispatcher($container);

        $events->dispatch(new PriceTicked(1.5));
        $fake->assertNothingBroadcast();

        $app->provider(new BroadcastingServiceProvider());
        $app->provider(new BroadcastingServiceProvider());
        self::assertCount(1, EventHooks::of($container)->all());
        $events->dispatch(new PriceTicked(2.5));
        $fake->assertBroadcast(PriceTicked::class, 'prices', static fn (array $payload): bool => $payload === ['p' => 2.5]);
    }

    public function testInstallBindsTheManagerAndTheHook(): void
    {
        $app = new App(discoverPackages: false);
        $fake = new BroadcastFake();
        $manager = BroadcastManager::install($app, $fake);

        self::assertSame($manager, $app->container()->get(BroadcastManager::class));
        self::assertTrue(EventHooks::of($app->container())->has(BroadcastEventHook::class));
        (new SyncEventDispatcher($app->container()))->dispatch(new PriceTicked(3.0));
        self::assertCount(1, $fake->broadcasts());
    }

    public function testChannelNamesAreValidated(): void
    {
        self::assertSame('presence-room.1', (new PresenceChannel('room.1'))->name);
        self::assertSame('private-a', (string) new PrivateChannel('private-a'));
        $this->expectException(\InvalidArgumentException::class);
        new Channel('bad channel');
    }

    public function testTheAuthRouteAuthorizesPrivateAndPresenceChannels(): void
    {
        $app = new App(discoverPackages: false);
        $pusher = new Pusher('key', 'secret', '1', ['host' => 'soketi.test', 'port' => 6001, 'scheme' => 'http', 'useTLS' => false]);
        $broadcasts = (new BroadcastManager(new PusherBroadcaster($pusher)))
            ->channel('orders.{order}', static fn (Principal $user, string $order): bool => $user->identifier() === 'u1' && $order === '9')
            ->channel('room.{id}', static fn (Principal $user, string $id): array => ['name' => 'Ana', 'room' => $id]);
        $app->container()->instance(Authenticator::class, new HeaderAuthenticator());
        $broadcasts->routes($app);
        $client = new TestClient($app->boot());

        $client->postJson('/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => 'private-orders.9'])->assertStatus(401);

        $user = ['x-user' => 'u1'];
        $private = $client->postJson('/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => 'private-orders.9'], $user);
        $private->assertOk();
        $signature = hash_hmac('sha256', '1.2:private-orders.9', 'secret');
        $private->assertJson(['auth' => 'key:' . $signature]);

        $client->postJson('/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => 'private-orders.8'], $user)->assertStatus(403);
        $client->postJson('/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => 'public'], $user)->assertStatus(403);
        $client->postJson('/broadcasting/auth', ['channel_name' => 'private-orders.9'], $user)->assertStatus(422);

        $presence = $client->postJson('/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => 'presence-room.3'], $user);
        $presence->assertOk();
        $data = $presence->json();
        self::assertIsArray($data);
        self::assertIsString($data['channel_data'] ?? null);
        self::assertSame(['user_id' => 'u1', 'user_info' => ['name' => 'Ana', 'room' => '3']], json_decode($data['channel_data'], true));
    }

    public function testRedisBroadcasterPublishesEchoMessages(): void
    {
        $redis = new class implements Connection {
            /** @var list<list<string|int|float>> */
            public array $commands = [];

            public function command(array $arguments): mixed
            {
                $this->commands[] = $arguments;
                return 1;
            }
        };
        $broadcaster = new RedisBroadcaster($redis, 'app:');

        $broadcaster->broadcast(['a', 'b'], 'e', ['x' => 1], 'sock');

        self::assertSame([
            ['PUBLISH', 'app:a', '{"event":"e","data":{"x":1},"socket":"sock"}'],
            ['PUBLISH', 'app:b', '{"event":"e","data":{"x":1},"socket":"sock"}'],
        ], $redis->commands);
        self::assertSame([], $broadcaster->authorizeSocket('private-a', '1'));
        self::assertSame(['channel_data' => ['user_id' => '1', 'user_info' => []]], $broadcaster->authorizeSocket('presence-a', '1', ['user_id' => '1', 'user_info' => []]));
    }

    public function testPamSocketBroadcasterEmitsToRooms(): void
    {
        [$broadcaster, $log] = self::pamSocket();
        (new BroadcastManager($broadcaster))->send([new Channel('news'), 'alerts'], 'posted', ['id' => 1]);

        self::assertSame([
            ['emit', 'news', 'posted', ['id' => 1]],
            ['emit', 'alerts', 'posted', ['id' => 1]],
        ], $log->entries);
    }

    public function testPamSocketBroadcasterHandsTheExceptedSocketToTheEmitter(): void
    {
        [$broadcaster, $log] = self::pamSocket();
        (new BroadcastManager($broadcaster))->send(['private-orders.7'], 'order.status', ['s' => 'packed'], exceptSocketId: 'socket-1');
        $broadcaster->broadcast(['news'], 'posted', [], null);

        self::assertSame([
            ['emit', 'private-orders.7', 'order.status', ['s' => 'packed'], 'socket-1'],
            ['emit', 'news', 'posted', []],
        ], $log->entries);
    }

    public function testPamSocketBroadcasterLeavesTheSocketOutOfTheRuntimeRoom(): void
    {
        \Pam\WS\RoomEmitter::$emitted = [];
        $broadcaster = new PamSocketBroadcaster(join: static function (): void {
        }, key: str_repeat('k', 32));

        $broadcaster->broadcast(['private-orders.7', 'dashboard'], 'order.status', ['s' => 'packed'], 'socket-1');
        $broadcaster->broadcast(['news'], 'posted', ['id' => 1]);

        self::assertSame([
            ['private-orders.7', ['socket-1'], 'order.status', ['s' => 'packed']],
            ['dashboard', ['socket-1'], 'order.status', ['s' => 'packed']],
            ['news', [], 'posted', ['id' => 1]],
        ], \Pam\WS\RoomEmitter::$emitted);
    }

    public function testARuntimeWithoutExceptWarnsOnceAndStillEmits(): void
    {
        $room = new class () {
            public function emit(string $event, mixed $data = null): self
            {
                return $this;
            }
        };
        $except = new \ReflectionMethod(PamSocketBroadcaster::class, 'except');
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = [$level, $message];
            return true;
        });
        try {
            self::assertSame($room, $except->invoke(null, $room, 'socket-1'));
            self::assertSame($room, $except->invoke(null, $room, 'socket-2'));
        } finally {
            restore_error_handler();
        }

        self::assertCount(1, $warnings);
        self::assertSame(E_USER_WARNING, $warnings[0][0]);
        self::assertStringContainsString('needs PAM 2.2.45 or later', $warnings[0][1]);
    }

    public function testAuthorizingASocketSignsAndJoinsNothing(): void
    {
        [$broadcaster, $log] = self::pamSocket();

        $private = $broadcaster->authorizeSocket('private-orders.9', 'socket-1');
        $presence = $broadcaster->authorizeSocket('presence-room.3', 'socket-1', ['user_id' => '7', 'user_info' => ['n' => 'A']]);

        self::assertMatchesRegularExpression('/^1000300\.[0-9a-f]{64}$/', $private['auth']);
        self::assertSame('{"user_id":"7","user_info":{"n":"A"}}', $presence['channel_data'] ?? null);
        // Nothing joins and nothing is emitted until the socket's own connection subscribes.
        self::assertSame([], $log->entries);
    }

    public function testOnlyTheConnectionTheSignatureWasIssuedToJoins(): void
    {
        [$broadcaster, $log] = self::pamSocket();
        $auth = $broadcaster->authorizeSocket('private-orders.9', 'socket-1')['auth'];

        // Another connection cannot use socket-1's signature, nor join through the auth route.
        self::assertNull($broadcaster->subscribe('socket-2', ['channel' => 'private-orders.9', 'auth' => $auth]));
        self::assertSame([], $log->entries);

        self::assertSame('private-orders.9', $broadcaster->subscribe('socket-1', ['channel' => 'private-orders.9', 'auth' => $auth]));
        self::assertSame([['join', 'socket-1', 'private-orders.9']], $log->entries);
    }

    public function testForgedTamperedExpiredOrPublicSubscriptionsAreRefused(): void
    {
        $now = 1_000_000;
        [$broadcaster, $log] = self::pamSocket(static function () use (&$now): int {
            return $now;
        });
        $auth = $broadcaster->authorizeSocket('private-orders.9', 'socket-1')['auth'];
        [$expires, $mac] = explode('.', $auth);

        foreach ([
            'other channel' => ['channel' => 'private-orders.8', 'auth' => $auth],
            'later expiry' => ['channel' => 'private-orders.9', 'auth' => ($expires + 1000) . '.' . $mac],
            'forged mac' => ['channel' => 'private-orders.9', 'auth' => $expires . '.' . str_repeat('0', 64)],
            'public channel' => ['channel' => 'orders.9', 'auth' => $auth],
            'presence data on a private channel' => ['channel' => 'private-orders.9', 'auth' => $auth, 'channel_data' => '{}'],
            'no auth' => ['channel' => 'private-orders.9'],
            'not an object' => 'private-orders.9',
        ] as $case => $message) {
            self::assertNull($broadcaster->subscribe('socket-1', $message), $case);
        }

        $now += PamSocketBroadcaster::SIGNATURE_LIFETIME + 1;
        self::assertNull($broadcaster->subscribe('socket-1', ['channel' => 'private-orders.9', 'auth' => $auth]), 'expired');
        self::assertSame([], $log->entries);
    }

    public function testASignatureCannotBeShiftedIntoAnotherChannel(): void
    {
        [$broadcaster, $log] = self::pamSocket();

        // A socket id that carries a channel and an expiry is refused before anything is signed.
        try {
            $broadcaster->authorizeSocket('private-orders.9', 'socket-5:presence-admins:9999999999');
            self::fail('A socket id with ":" was signed.');
        } catch (HttpException $invalid) {
            self::assertSame(422, $invalid->status);
        }

        // The fields are encoded apart, so member data cannot absorb the signed channel either.
        $auth = $broadcaster->authorizeSocket('private-orders.9', 'socket-5')['auth'];
        [$expires, $mac] = explode('.', $auth);
        self::assertNull($broadcaster->subscribe('socket-5', [
            'channel' => 'presence-admins',
            'auth' => $expires . '.' . $mac,
            'channel_data' => 'private-orders.9',
        ]));
        self::assertSame([], $log->entries);
    }

    public function testAPresenceSubscriptionJoinsAndAnnouncesTheSignedMember(): void
    {
        [$broadcaster, $log] = self::pamSocket();
        $signed = $broadcaster->authorizeSocket('presence-room.3', 'socket-1', ['user_id' => '7', 'user_info' => ['n' => 'A']]);

        $tampered = ['channel' => 'presence-room.3', 'auth' => $signed['auth'], 'channel_data' => '{"user_id":"1","user_info":{"n":"Admin"}}'];
        self::assertNull($broadcaster->subscribe('socket-1', $tampered));
        self::assertNull($broadcaster->subscribe('socket-1', ['channel' => 'presence-room.3', 'auth' => $signed['auth']]));

        $message = ['channel' => 'presence-room.3', 'auth' => $signed['auth'], 'channel_data' => $signed['channel_data'] ?? ''];
        self::assertSame('presence-room.3', $broadcaster->subscribe('socket-1', $message));
        self::assertSame([
            ['join', 'socket-1', 'presence-room.3'],
            ['emit', 'presence-room.3', 'presence:joined', ['user_id' => '7', 'user_info' => ['n' => 'A']]],
        ], $log->entries);
    }

    public function testTheAuthRouteAnswers422ForAJsonBodyThatDoesNotDecode(): void
    {
        $app = new App(discoverPackages: false);
        [$broadcaster] = self::pamSocket();
        $broadcasts = (new BroadcastManager($broadcaster))
            ->channel('orders.{order}', static fn (Principal $user, string $order): bool => true);
        $app->container()->instance(Authenticator::class, new HeaderAuthenticator());
        $broadcasts->routes($app);
        $client = new TestClient($app->boot());
        $headers = ['x-user' => 'u1', 'content-type' => 'application/json'];
        $logged = TelemetryLog::during(static function () use ($client, $headers): void {
            foreach (['{"socket_id":"socket-1",', 'not json', "{\"socket_id\":\"\xff\"}", str_repeat('[', 600) . str_repeat(']', 600)] as $body) {
                $client->request('POST', '/broadcasting/auth', headers: $headers, body: $body)
                    ->assertStatus(422)
                    ->assertJsonPath('title', 'The request body must be a JSON object.');
            }
            $client->request('POST', '/broadcasting/auth', headers: $headers, body: '{"socket_id":"socket-1","channel_name":"private-orders.9"}')
                ->assertOk();
        });

        $errors = array_filter($logged, static fn (array $entry): bool => $entry['level'] === 'error');
        self::assertSame([], array_values($errors));
    }

    public function testTheAuthRouteAnswers422ForASocketIdThatIsNotAPamSocket(): void
    {
        $app = new App(discoverPackages: false);
        [$broadcaster] = self::pamSocket();
        $broadcasts = (new BroadcastManager($broadcaster))
            ->channel('orders.{order}', static fn (Principal $user, string $order): bool => true);
        $app->container()->instance(Authenticator::class, new HeaderAuthenticator());
        $broadcasts->routes($app);
        $client = new TestClient($app->boot());
        $user = ['x-user' => 'u1'];

        $client->postJson('/broadcasting/auth', ['socket_id' => 'socket-1', 'channel_name' => 'private-orders.9'], $user)->assertOk();
        $client->postJson('/broadcasting/auth', ['socket_id' => 'a:b', 'channel_name' => 'private-orders.9'], $user)->assertStatus(422);
    }

    /**
     * A PamSocketBroadcaster that records joins and emits instead of reaching the runtime.
     *
     * @param ?\Closure(): int $clock
     * @return array{PamSocketBroadcaster, \stdClass}
     */
    public function testAShortApplicationKeyNeverSignsOrAcceptsASubscription(): void
    {
        $environment = getenv('APP_KEY');
        $log = new \stdClass();
        $log->entries = [];
        $broadcaster = new PamSocketBroadcaster(
            static function (): void {
            },
            static function (string $socket, string $room) use ($log): void {
                $log->entries[] = ['join', $socket, $room];
            },
            null,
            static fn (): int => 1_000_000,
        );
        $expires = 1_000_000 + PamSocketBroadcaster::SIGNATURE_LIFETIME;
        $forge = static function (string $key) use ($expires): string {
            $derived = hash_hmac('sha256', 'nimbus.broadcasting.pam-socket.v1', $key, true);
            return $expires . '.' . hash_hmac('sha256', json_encode(['socket-1', 'private-orders.42', $expires, null], JSON_THROW_ON_ERROR), $derived);
        };

        try {
            $refusal = static function (\Closure $call): string {
                try {
                    $call();
                } catch (\RuntimeException $error) {
                    return $error->getMessage();
                }
                return 'no exception';
            };
            foreach (['' => 'empty', 'x' => 'one-byte'] as $weak => $case) {
                putenv('APP_KEY=base64:' . base64_encode($weak));
                self::assertStringContainsString(
                    'APP_KEY is',
                    $refusal(static fn () => $broadcaster->subscribe('socket-1', ['channel' => 'private-orders.42', 'auth' => $forge($weak)])),
                    "A subscription signed with an {$case} APP_KEY must be refused before its signature is checked.",
                );
                self::assertStringContainsString(
                    'APP_KEY is',
                    $refusal(static fn () => $broadcaster->authorizeSocket('private-orders.42', 'socket-1')),
                    "An {$case} APP_KEY must not sign.",
                );
            }
            self::assertSame([], $log->entries);

            $key = random_bytes(32);
            putenv('APP_KEY=base64:' . base64_encode($key));
            self::assertNull($broadcaster->subscribe('socket-1', ['channel' => 'private-orders.42', 'auth' => $forge('')]));
            self::assertSame($forge($key), $broadcaster->authorizeSocket('private-orders.42', 'socket-1')['auth']);
            self::assertSame('private-orders.42', $broadcaster->subscribe('socket-1', ['channel' => 'private-orders.42', 'auth' => $forge($key)]));
            self::assertSame([['join', 'socket-1', 'private-orders.42']], $log->entries);
        } finally {
            putenv($environment === false ? 'APP_KEY' : 'APP_KEY=' . $environment);
        }
    }

    private static function pamSocket(?\Closure $clock = null): array
    {
        $log = new \stdClass();
        $log->entries = [];
        $broadcaster = new PamSocketBroadcaster(
            static function (string $room, string $event, array $payload, ?string $except) use ($log): void {
                $log->entries[] = $except === null ? ['emit', $room, $event, $payload] : ['emit', $room, $event, $payload, $except];
            },
            static function (string $socket, string $room) use ($log): void {
                $log->entries[] = ['join', $socket, $room];
            },
            str_repeat('k', 32),
            $clock ?? static fn (): int => 1_000_000,
        );
        return [$broadcaster, $log];
    }
}
