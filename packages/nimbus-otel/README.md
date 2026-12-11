# pushinbr/nimbus-otel

[Documentation](https://github.com/push-in/pam/blob/main/docs/nimbus/observabilidade.md)

OpenTelemetry traces and metrics for Nimbus requests, queries, jobs and HTTP calls.

Up to Nimbus 0.7 this code was part of `pushinbr/nimbus`. From 0.8 the core keeps
only the base framework and the extension points; the OpenTelemetry support lives
here, with the same namespaces, so an application only adds the package.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application:

```bash
pam composer require pushinbr/nimbus-otel
```

```php
Telemetry::fromEnvironment()->install($app);
```

Everything is off by default. `NIMBUS_METRICS=1` turns on the Prometheus route
(`/metrics/app`), which only answers peers on loopback or a private network
unless you set `NIMBUS_METRICS_TOKEN` (16+ characters, sent as
`Authorization: Bearer <token>`); other clients get 404. Spans need the OpenTelemetry SDK, which the package only
suggests, configured from the environment:

```bash
pam composer require open-telemetry/sdk open-telemetry/exporter-otlp
OTEL_PHP_AUTOLOAD_ENABLED=true OTEL_SERVICE_NAME=orders-api \
OTEL_EXPORTER_OTLP_ENDPOINT=https://collector.example OTEL_EXPORTER_OTLP_PROTOCOL=http/json \
pam index.php
```

Without the SDK, or without `OTEL_PHP_AUTOLOAD_ENABLED=true`, Nimbus creates no
span; the PAM runtime still exports one HTTP server span per request to the same
endpoint (see `docs/production.md`), and with the SDK the Nimbus span is its child.

Documentation: [docs/nimbus/observabilidade.md](https://github.com/push-in/pam/blob/main/docs/nimbus/observabilidade.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-otel`); `push-in/nimbus-otel` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-otel
```

## License

Apache-2.0. See [LICENSE](LICENSE).
