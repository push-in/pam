# pushinbr/nimbus-broadcasting

[Documentation](https://github.com/push-in/pam/blob/main/docs/nimbus/eventos.md)

Event broadcasting for Nimbus: PAM sockets, Pusher protocol (Pusher, Soketi, Reverb) and Redis drivers.

Up to Nimbus 0.7 this code was part of `pushinbr/nimbus`. From 0.8 the core keeps
only the base framework and the extension points; the broadcasting support lives
here, with the same namespaces, so an application only adds the package.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application:

```bash
pam composer require pushinbr/nimbus-broadcasting pusher/pusher-php-server
```

```php
use Nimbus\Broadcasting\BroadcastManager;
use Nimbus\Broadcasting\PusherBroadcaster;

$broadcasts = BroadcastManager::install($app, PusherBroadcaster::fromEnvironment()); // Pusher, Soketi or Reverb
```

With `PamSocketBroadcaster` (PAM's own WebSocket server), the auth route only signs a private or presence
subscription for a socket id; the client then sends `broadcasting:subscribe` with `channel`, `auth` (and
`channel_data`) over its own connection, and the handler that `listen()` registers joins that connection to
the room once the signature matches its socket id. It signs with a key derived from `APP_KEY`, which a new
application does not have yet: set `APP_KEY=base64:<32 random bytes>` in its environment (for example
`APP_KEY=base64:$(head -c 32 /dev/urandom | base64)`); without it, or with a key shorter than 32 bytes, every
subscription request fails with `500`.

```php
use Nimbus\Broadcasting\BroadcastManager;
use Nimbus\Broadcasting\PamSocketBroadcaster;

$broadcaster = new PamSocketBroadcaster(); // signs with a key derived from APP_KEY
$broadcasts = BroadcastManager::install($app, $broadcaster);

$ws = new \Pam\WS\Server();
$ws->on('connection', static fn (\Pam\WS\Socket $socket) => $broadcaster->listen($socket));
```

Both drivers authorize private and presence subscriptions through one route, which the application turns on
with `routes()`, plus a `channel()` rule per channel pattern and an `Authenticator` in the container to tell who
is asking. Without `routes()` the client's `POST /broadcasting/auth` is a `404`; without an `Authenticator` it
is a `500` (`LogicException`); a subscription no rule allows is a `403`. The example authenticates bearer tokens
signed with `AUTH_TOKEN_SECRET` (at least 32 bytes, kept out of version control):

```php
use Nimbus\Auth\Authenticator;
use Nimbus\Auth\BearerTokenAuthenticator;
use Nimbus\Auth\HmacTokenCodec;
use Nimbus\Auth\Principal;

// Who is subscribing: any Nimbus Authenticator (401 without a principal).
$tokens = new HmacTokenCodec(secret: (string) getenv('AUTH_TOKEN_SECRET'), issuer: 'https://example.com', audience: 'my-app');
$app->container()->instance(Authenticator::class, new BearerTokenAuthenticator($tokens));

// The pattern is the channel name without `private-` or `presence-`; each {name} reaches the callback as a string.
$broadcasts->channel('orders.{order}', fn (Principal $user, string $order): bool => $user->identifier() === 'user:' . $order);
$broadcasts->channel('room.{room}', fn (Principal $user, string $room): array|false => ['id' => $user->identifier()]); // presence: the member's public data

$broadcasts->routes($app); // POST /broadcasting/auth (socket_id and channel_name, as a form or JSON)
```

See [Authorizing private and presence channels](https://github.com/push-in/pam/blob/main/docs/nimbus/eventos.md#autorizar-canais-privados-e-de-presença)
and the [authenticators](https://github.com/push-in/pam/blob/main/docs/nimbus/autenticacao.md) Nimbus ships.

The connection gets `broadcasting:subscribed` or `broadcasting:subscription_error`. On a presence channel the room,
the new member's own connection included, receives `presence:joined` (`{"user_id", "user_info"}`) before
`broadcasting:subscribed`: register the room's handlers before sending `broadcasting:subscribe`.

Events sent from HTTP requests, jobs or controllers reach the sockets of the same worker from `pam` 2.2.30.
`pam start` runs one worker per CPU core by default: with more than one worker or node, register a Redis
Streams or NATS adapter on the WebSocket server, or most events never reach the socket (the server logs a
warning about it from `pam` 2.2.44):

```php
$ws = new \Pam\WS\Server();
$ws->adapter(new \Pam\WS\RedisStreamsAdapter('127.0.0.1', 6379, 'app')); // host, port, stream name
```

`RedisStreamsAdapter` works with the official `pam` builds, which have no phpredis extension, from `pam`
2.2.44; it also takes `password:`, `username:`, `database:` and `tls: true`. Every worker that holds a
session drains the adapter every `websocketAdapterPollMs` (100 ms by default), so an event reaches the
other workers and nodes within that interval.

An event's public `socket` property (or `send(..., exceptSocketId:)`) leaves that socket out of the room
on every worker and node, through `Pam\WS\RoomEmitter::except()`, which needs `pam` 2.2.45 or later. With
an older `pam`, the socket gets the event too, and `PamSocketBroadcaster` logs one `E_USER_WARNING` per
process about it.

The package registers `BroadcastingServiceProvider` through Nimbus package discovery (`extra.pam.providers`); with
`new App(discoverPackages: false)` register it with `$app->provider(...)`.

Documentation: [docs/nimbus/eventos.md](https://github.com/push-in/pam/blob/main/docs/nimbus/eventos.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-broadcasting`); `push-in/nimbus-broadcasting` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-broadcasting
```

## License

Apache-2.0. See [LICENSE](LICENSE).
