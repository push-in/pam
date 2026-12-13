- **Added:** head sampling with OpenTelemetry's `OTEL_TRACES_SAMPLER` and
  `OTEL_TRACES_SAMPLER_ARG` (`always_on`, `always_off`, `traceidratio` and
  `parentbased_` with each of them; `parentbased_always_on` by default). The decision sets
  the sampled flag of the `traceparent` PHP receives and whether the server span is
  exported; `traceidratio` uses the specification's threshold on the trace id's 56 low bits.
  The runtime used to ignore both variables, export every server span and hand PHP a sampled
  `traceparent`, so `OTEL_TRACES_SAMPLER=parentbased_traceidratio` with a ratio of `0.1`
  still traced every request. An unknown sampler or an invalid ratio is reported on stderr
  (`otel_traces_sampler_invalid`) and falls back to the specification's default. Reserved
  flags of an incoming `traceparent` are no longer passed on.
