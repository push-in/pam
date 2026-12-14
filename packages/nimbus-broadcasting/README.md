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
the room once the signature matches its socket id:

```php
use Nimbus\Broadcasting\BroadcastManager;
use Nimbus\Broadcasting\PamSocketBroadcaster;

$broadcaster = new PamSocketBroadcaster(); // signs with a key derived from APP_KEY
$broadcasts = BroadcastManager::install($app, $broadcaster);

$ws = new \Pam\WS\Server();
$ws->on('connection', static fn (\Pam\WS\Socket $socket) => $broadcaster->listen($socket));
```

The connection gets `broadcasting:subscribed` or `broadcasting:subscription_error`. On a presence channel the room,
the new member's own connection included, receives `presence:joined` (`{"user_id", "user_info"}`) before
`broadcasting:subscribed`: register the room's handlers before sending `broadcasting:subscribe`.

Events sent from HTTP requests, jobs or controllers reach the sockets of the same worker from `pam` 2.2.30.
With more than one worker or node, register a Redis Streams or NATS adapter on the WebSocket server
(`$ws->adapter(...)`): every worker that holds a session drains it every `websocketAdapterPollMs` (100 ms by
default), so an event reaches the other workers and nodes within that interval.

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
