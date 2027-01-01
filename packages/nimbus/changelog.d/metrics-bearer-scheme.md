### Fixed

- `/metrics/app` with `NIMBUS_METRICS_TOKEN` accepts the `Authorization` scheme in any case
  (`bearer`, `BEARER`) and with more than one space before the token, as RFC 9110 requires and as
  `RequestData::bearerToken()` already does. It answered 404 to anything but `Bearer ` followed
  by the token, so a scraper or proxy that normalizes the scheme was locked out without a hint.
- A `NIMBUS_METRICS_TOKEN` with whitespace is now refused at boot with an
  `InvalidArgumentException`, like a token shorter than 16 characters. A bearer token cannot
  contain whitespace (RFC 6750), so the endpoint would have answered 404 to every scrape.
