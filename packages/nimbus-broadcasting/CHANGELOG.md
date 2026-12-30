# Changelog

All notable changes to `pushinbr/nimbus-broadcasting` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.5 - 2026-12-30

### Fixed

- README: `pam start` runs one worker per core by default, so a socket misses most events without a
  WebSocket adapter; "Start here" now shows the whole line that registers `Pam\WS\RedisStreamsAdapter`,
  which works with the official `pam` builds from 2.2.45.

## 0.8.4 - 2026-12-23

### Security

- `PamSocketBroadcaster` no longer signs or accepts a private or presence subscription with an
  `APP_KEY` shorter than 32 bytes (CWE-326). With `APP_KEY=base64:` it derived its signing key
  from an empty key, so anyone could compute a valid `auth` for any `private-*` or `presence-*`
  channel and join it; an API-only application (no session or encrypted cookies, which already
  refused such a key at boot) started without any warning. The broadcaster checks the length
  itself, so this holds with any `pushinbr/nimbus` 0.8 release.

  **For applications:** with a short `APP_KEY`, `POST /broadcasting/auth` now answers `500` and
  `broadcasting:subscribe` is refused, with an error in the log that says how to generate a key,
  as already happened without `APP_KEY`. Set `APP_KEY=base64:<32 random bytes>`.

## 0.8.3 - 2026-12-16

### Fixed

- The README's "Start here" shows how private and presence channels are authorized (`channel()` rules,
  `routes($app)` and an `Authenticator` in the container) and that `PamSocketBroadcaster` needs `APP_KEY`.
  Followed as it was, a new application's `POST /broadcasting/auth` got a `404`, then a `500` once the route
  was added without an authenticator or without `APP_KEY`.
- The README's "Start here" imports what it uses (`BroadcastManager`, `PusherBroadcaster` and `PamSocketBroadcaster`). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.

## 0.8.2 - 2026-12-10

### Fixed

- The channel auth route (`BroadcastManager::routes()`, `POST /broadcasting/auth`) answers `422` with `The request body must be a JSON object.` when an `application/json` body does not decode, instead of `500` with an "Unhandled Nimbus exception" error in the log.

## 0.8.1 - 2026-12-09

### Security

- `PamSocketBroadcaster`: authorizing a private or presence channel no longer joins the socket named by
  the request's `socket_id`. The auth route now answers `auth`, an HMAC of the socket id, the channel, an
  expiry (5 minutes) and, on a presence channel, the member data (`channel_data`), under a key derived from
  `APP_KEY`. Only the connection with that socket id joins the room, when it sends
  `broadcasting:subscribe` with the signature; a `socket_id` that is not a PAM socket id is answered 422.

### Changed

- Clients of `PamSocketBroadcaster` must subscribe over their own connection: call
  `$broadcaster->listen($socket)` in the WebSocket server's connection handler (it emits
  `broadcasting:connected` with the `socket_id`), then send `broadcasting:subscribe` with `channel`, `auth`
  and `channel_data` from the auth response. `presence:joined` is emitted when the connection joins, not
  when the auth route answers. The constructor takes the signing key (default: APP_KEY) and a clock.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\Broadcasting`, `Nimbus\Testing\Broadcast` and `TestCase::fakeBroadcasts()` (now the `FakesBroadcasts` trait) from `pushinbr/nimbus`.
