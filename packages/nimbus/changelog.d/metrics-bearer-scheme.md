### Fixed

- `/metrics/app` with `NIMBUS_METRICS_TOKEN` accepts the `Authorization` scheme in any case
  (`bearer`, `BEARER`) and with more than one space before the token, as RFC 9110 requires and as
  `RequestData::bearerToken()` already does. It answered 404 to anything but `Bearer ` followed
  by the token, so a scraper or proxy that normalizes the scheme was locked out without a hint.
