### Security

- `TracingHttpClient` (`Telemetry::httpClient()`) passes the request on with every field and only
  adds the trace headers, through `HttpRequest::withHeader()`. It rebuilt the request and dropped
  `resolve`, so a `WebhookChannel` given a traced `CurlHttpClient` lost its DNS pin and resolved the
  host again after checking it (a DNS rebinding window around the SSRF guard). A `Traceparent`
  header in another case is replaced instead of sent twice. Needs `pushinbr/nimbus` 0.8.15.
