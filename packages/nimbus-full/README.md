# pushinbr/nimbus-full

[Documentation](https://pamphp.com/basics/routing/)

Installs `pushinbr/nimbus` together with every first-party Nimbus package, the
same feature set `pushinbr/nimbus` 0.7 shipped in one package. Use it to upgrade
an application from 0.7 without listing the packages one by one, then replace it
with the packages the application uses.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then:

```bash
pam composer require pushinbr/nimbus-full
```

| Package | Contents |
| --- | --- |
| `pushinbr/nimbus` | The core: HTTP, routing, container, validation, auth, database, cache, jobs, events, mail and database notifications, sessions, storage, testing. |
| `pushinbr/nimbus-admin` | Server-rendered admin panel over Arcano entities for Nimbus. |
| `pushinbr/nimbus-broadcasting` | Event broadcasting for Nimbus: PAM sockets, Pusher protocol (Pusher, Soketi, Reverb) and Redis drivers. |
| `pushinbr/nimbus-notifications-push` | APNs and FCM push notification channel for Nimbus notifications. |
| `pushinbr/nimbus-notifications-webhook` | Signed webhook notification channel for Nimbus notifications. |
| `pushinbr/nimbus-openapi` | OpenAPI 3.1 document, typed clients and compatibility checks generated from Nimbus routes. |
| `pushinbr/nimbus-profiler` | Request profiler and development debug panel for Nimbus. |
| `pushinbr/nimbus-queue-dashboard` | Queue dashboard for Nimbus: pending, running and failed jobs, retries, throughput and Prometheus gauges. |
| `pushinbr/nimbus-sentry` | Sentry exception reporting with worker-safe scopes for Nimbus. |
| `pushinbr/nimbus-otel` | OpenTelemetry traces and metrics for Nimbus requests, queries, jobs and HTTP calls. |
| `pushinbr/nimbus-socialite` | OAuth 2 social login for Nimbus account routes, over league/oauth2-client. |
| `pushinbr/nimbus-view` | Blade-like `*.nim.php` templates, components and the view() helper for Nimbus. |
| `pushinbr/nimbus-redis` | Redis connections and the Redis drivers of Nimbus: cache, locks, sessions, rate limits, idempotency, queue and scheduler lock. |
| `pushinbr/nimbus-tenancy` | Tenant resolution middleware and Arcano tenant scopes for Nimbus. |
| `pushinbr/nimbus-permission` | Roles and permissions with optional teams, Gate integration and route middleware for Nimbus. |
| `pushinbr/nimbus-2fa` | TOTP, recovery codes and passkeys (WebAuthn) for Nimbus logins. |
| `pushinbr/nimbus-audit` | Activity and audit log of Arcano entity changes for Nimbus. |

## License

Apache-2.0. See [LICENSE](LICENSE).
