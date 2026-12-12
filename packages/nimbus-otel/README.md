# pushinbr/nimbus-otel

[Documentation](https://pamphp.com/basics/routing/)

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

Traces need the OpenTelemetry SDK, its OTLP exporter and a PSR-18 HTTP client with PSR-17
factories (Guzzle provides both); without them `fromEnvironment()` logs a warning when an OTLP
endpoint is set:

```bash
pam composer require open-telemetry/sdk open-telemetry/exporter-otlp guzzlehttp/guzzle
```

The PAM runtime does not read `OTEL_TRACES_SAMPLER` yet: it exports every server span and hands PHP
a sampled `traceparent`, so sample in the collector.

Documentation: [docs/nimbus/observabilidade.md](https://github.com/push-in/pam/blob/main/docs/nimbus/observabilidade.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-otel`); `push-in/nimbus-otel` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
cd packages/nimbus-otel
composer config repositories.monorepo '{"type": "path", "url": "../*", "options": {"symlink": true}}'
composer update && composer test
```

## License

Apache-2.0. See [LICENSE](LICENSE).
