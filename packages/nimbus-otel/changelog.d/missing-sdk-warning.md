### Fixed

- `Telemetry::fromEnvironment()` writes a warning to the PHP error log when an OTLP endpoint
  (`OTEL_EXPORTER_OTLP_ENDPOINT` or `OTEL_EXPORTER_OTLP_TRACES_ENDPOINT`) is set but the
  OpenTelemetry SDK gives no tracer: not installed, autoload off, or failed to start (for example
  without a PSR-18 client and PSR-17 factories). It named nothing, and no Nimbus span was sent. The
  warning names the packages to install; `NIMBUS_TRACING=0` or `OTEL_SDK_DISABLED=true` silence it.
