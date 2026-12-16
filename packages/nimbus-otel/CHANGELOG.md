# Changelog

All notable changes to `pushinbr/nimbus-otel` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.2 - 2026-12-16

### Fixed

- The README's "Start here" imports what it uses (`Telemetry`). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.

## 0.8.1 - 2026-12-13

### Security

- `TracingHttpClient` (`Telemetry::httpClient()`) passes the request on with every field and only
  adds the trace headers, through `HttpRequest::withHeader()`. It rebuilt the request and dropped
  `resolve`, so a `WebhookChannel` given a traced `CurlHttpClient` lost its DNS pin and resolved the
  host again after checking it (a DNS rebinding window around the SSRF guard). A `Traceparent`
  header in another case is replaced instead of sent twice. The package now requires
  `pushinbr/nimbus` ^0.8.15, the first release with that method.

### Fixed

- `Telemetry::fromEnvironment()` writes a warning to the PHP error log when an OTLP endpoint
  (`OTEL_EXPORTER_OTLP_ENDPOINT` or `OTEL_EXPORTER_OTLP_TRACES_ENDPOINT`) is set but the
  OpenTelemetry SDK gives no tracer: not installed, autoload off, or failed to start (for example
  without a PSR-18 client and PSR-17 factories). It named nothing, and no Nimbus span was sent. The
  warning names the packages to install; `NIMBUS_TRACING=0` or `OTEL_SDK_DISABLED=true` silence it.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\Telemetry` from `pushinbr/nimbus`.
