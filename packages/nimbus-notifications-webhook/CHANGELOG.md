# Changelog

All notable changes to `pushinbr/nimbus-notifications-webhook` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.4 - 2026-12-23

### Changed

- Inside PAM 2.2.42 and later, with `pushinbr/nimbus` 0.8.20, the default transport is the PAM
  client, which now connects to the checked addresses without blocking the worker; curl was the
  default whenever ext-curl was loaded (push-in/pam-team#447). Elsewhere, or on an older PAM, curl
  stays the default.

## 0.8.3 - 2026-12-16

### Fixed

- The README's "Start here" imports what it uses (`NotificationSender` and `WebhookChannel`). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.

## 0.8.2 - 2026-12-12

### Security

- `WebhookMessage::event()` refuses an event with CR, LF or NUL (`InvalidArgumentException`): the
  event goes out in the `Nimbus-Event` header, and with `CurlHttpClient` a line break in it added a
  header the signature does not cover. A queued payload whose event or header the request refuses
  is now a permanent delivery failure (dead letter) on every transport, instead of a header
  injection on curl and an uncaught exception on the PAM client.

### Fixed

- An application header (`WebhookMessage::header()`) that names one of the channel's headers in
  another case no longer goes out next to it: `content-type` or `nimbus-signature` reached the
  receiver twice (a receiver that joins repeated fields then refused the true signature), and
  `Content-Length` replaced curl's, so the receiver read part of the body. Header names are compared
  without case (RFC 9110); the channel's headers and the transport's (`Content-Length`, `Host`,
  `Transfer-Encoding`, `Connection`) win, and setting a header again in another case replaces it.

### Changed

- Requires `pushinbr/nimbus` ^0.8.14, whose `HttpRequest` refuses the header values the channel
  dead-letters. With an older nimbus, a queued payload with a line break still reached curl.

## 0.8.1 - 2026-12-10

### Security

- `WebhookChannel` delivers only to public addresses (CWE-918). It resolves the host once, refuses the delivery
  when any address is loopback, private, link-local (`169.254.169.254`), CGNAT, unspecified, multicast or reserved,
  and connects to the addresses it checked (`HttpRequest::$resolve`, applied by `CurlHttpClient` with
  `CURLOPT_RESOLVE`). Until now a user who registered `http://169.254.169.254/...` or `http://127.0.0.1:.../` as their
  webhook URL made the server POST signed requests to internal services. The refusal is permanent:
  `Webhook destination is not a public address.` URLs with user info, a backslash or a host that is not a valid
  name are refused as `Webhook URL is invalid.`, and hosts that URL parsers read as IPv4 (`127.1`, `0177.0.0.1`)
  as not public.
- With the protection on and ext-curl loaded, the channel's default transport is `CurlHttpClient`, also inside PAM,
  until the PAM HTTP client can connect to a given address.
- Failure messages no longer carry the network error or the HTTP status: `Webhook delivery failed.` (timeout,
  refused connection, DNS) and `Webhook endpoint rejected the delivery.` (any error status). The cause stays in
  `getPrevious()` and the status in the new `NotificationDeliveryException::$status`. Retry classification does
  not change.
- New constructor arguments: `allowPrivateNetworks` (default `false`) and `resolver` (host name to IP addresses).
- New dependency: `mlocati/ip-lib` ^1.22 (MIT, no dependencies). Requires `pushinbr/nimbus` ^0.8.7.

  **Upgrading:** an application that delivers webhooks to its own network (`http://10.x`, `http://localhost`, an
  internal host name) passes `allowPrivateNetworks: true`, which is unsafe when users choose the URL. Code that
  matched `Webhook endpoint answered HTTP 4xx` in the message reads `$e->status` instead.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\Notifications\Webhook` (and `Notification::toWebhook()`, now duck-typed by the channel) from `pushinbr/nimbus`.
