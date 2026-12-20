# pushinbr/nimbus-notifications-webhook

[Documentation](https://github.com/push-in/pam/blob/main/docs/nimbus/notificacoes.md)

Signed webhook notification channel for Nimbus notifications.

Up to Nimbus 0.7 this code was part of `pushinbr/nimbus`. From 0.8 the core keeps
only the base framework and the extension points; the webhook notification channel support lives
here, with the same namespaces, so an application only adds the package.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application:

```bash
pam composer require pushinbr/nimbus-notifications-webhook
```

```php
use Nimbus\Notifications\NotificationSender;
use Nimbus\Notifications\Webhook\WebhookChannel;

$sender = new NotificationSender(['webhook' => new WebhookChannel((string) getenv('WEBHOOK_SECRET'))]);
```

`toWebhook()` returns a `WebhookMessage` (or an array of data). `->event('invoice.paid')`
renames the event, and `->header('X-Tenant', 'acme')` adds a header. Header names are
case-insensitive: the channel's own headers (`Content-Type`, `User-Agent`, `Nimbus-Event`,
`Nimbus-Delivery`, `Nimbus-Signature`) and those the HTTP transport sets (`Content-Length`, `Host`,
`Transfer-Encoding`, `Connection`) always win, so a header that names one of them in any case is
left out of the delivery.

Documentation: [docs/nimbus/notificacoes.md](https://github.com/push-in/pam/blob/main/docs/nimbus/notificacoes.md).

## Security

Webhook URLs often come from users (each customer registers an endpoint), so the channel only
delivers to public addresses. Before each delivery it resolves the host once, refuses the delivery
if **any** address is loopback, private (RFC 1918, ULA), link-local (including the cloud metadata
address `169.254.169.254`), CGNAT, unspecified, multicast or reserved, and connects to the
addresses it checked. A refusal is permanent: `Webhook destination is not a public address.`

- The pin needs a transport that connects to given addresses. Inside PAM 2.2.42 and later (with
  `pushinbr/nimbus` 0.8.20) the channel uses the PAM client, `PamHttpClient`, which passes them as
  `Pam\Http\Client`'s `connectTo` and does not block the worker. Elsewhere, or on an older PAM, it
  uses `CurlHttpClient` (`CURLOPT_RESOLVE`) when ext-curl is loaded. TLS still verifies the
  certificate against the URL host. With another `HttpClient` the destination is still checked,
  but the transport resolves the host again (a DNS rebinding window). With an HTTP proxy in the
  environment, curl lets the proxy resolve the host.
- A decorator around the transport keeps the pin only if it passes the request on whole:
  `Telemetry::httpClient()` of `pushinbr/nimbus-otel` does from 0.8.1 (0.8.0 dropped it). Your own
  decorator should add headers with `HttpRequest::withHeader()` rather than build a new request.
- Failure messages do not tell a timeout from a refused connection, nor one HTTP status from
  another (`Webhook delivery failed.`, `Webhook endpoint rejected the delivery.`), so they cannot map
  an internal network. Log `$e->getPrevious()` and `$e->status` instead.
- Validate the scheme and host when the user registers the URL, and do not show them the raw
  delivery error.

To deliver to services on your own network, opt out. This is unsafe when users choose the URL:

```php
use Nimbus\Notifications\Webhook\WebhookChannel;

new WebhookChannel((string) getenv('WEBHOOK_SECRET'), allowPrivateNetworks: true);
```

`resolver:` replaces the DNS lookup (a closure from host name to a list of IP addresses).

## Evaluated packages

Checked on Packagist on 2026-12-10, for classifying the resolved addresses (downloads: total / last month).

| Package | Downloads | License | Latest | Decision |
| --- | --- | --- | --- | --- |
| `mlocati/ip-lib` | 9.5M / 673k | MIT | 1.22.3 (2026-11-27) | **Used.** No dependencies, PHP >= 5.3.3, releases through 2026, no advisories on Packagist. `getRangeType()` covers loopback, RFC 1918, link-local, ULA, CGNAT, unspecified, multicast, reserved, IPv4-mapped IPv6 and 6to4 of private addresses. The channel adds NAT64 (`64:ff9b::/96`), which `ip-lib` reports as reserved: it checks the embedded IPv4 address instead, so IPv6-only servers behind DNS64 still deliver. It also refuses hosts that URL parsers read as IPv4 (`0177.0.0.1`), which `ip-lib` would parse as decimal. |
| `darsyn/ip` | 2.3M / 53k | MIT | 6.1.0 (2026-11-20) | Not used: it covers the same ranges, but `ip-lib` is the one the Nimbus core already evaluated (README of `pushinbr/nimbus`) and has the larger user base. |
| `symfony/http-client` (`NoPrivateNetworkHttpClient`) | — | MIT | — | Not used: it guards only Symfony's own transports, and inside PAM webhooks go through the Nimbus `HttpClient` (curl or the PAM client). |

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-notifications-webhook`); `push-in/nimbus-notifications-webhook` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-notifications-webhook
```

## License

Apache-2.0. See [LICENSE](LICENSE).
