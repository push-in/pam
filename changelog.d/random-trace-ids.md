- **Fixed:** trace ids and span ids in the runtime's `traceparent` come from `getrandom(2)`
  for every request. They used to be the clock, the worker pid and a request counter, so an
  OpenTelemetry ratio sampler on the trace id (`OTEL_TRACES_SAMPLER=traceidratio`, the
  Collector's `probabilistic_sampler`) kept no trace below a ratio of about 0.99, two replicas
  whose workers had the same pid could produce the same trace id, and `telemetryHeaders`
  showed the pid and request count. A new trace carries the flags `03` (sampled and random,
  W3C Trace Context level 2). An incoming `traceparent` with an all-zero trace id or parent
  id now starts a new trace instead of being continued.
