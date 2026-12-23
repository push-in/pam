### Added

- First release (push-in/pam-team#1039, from push-in/pam#247). `QueueDashboard` registers
  `Nimbus\Jobs\InspectableQueue` instances (`DatabaseJobQueue` from the core, `RedisJobQueue`
  from `pushinbr/nimbus-redis`) and serves counts by state, job lists without payloads, and
  failed-job retry and forget (one, or in bulk up to 1,000 per call; `"all": true` reads the
  failed jobs 100 at a time).
- JSON API through `routes()`, or `mount()` under a prefix with the given middleware and the
  container's `Authenticator`. Abilities `viewQueues` and `manageQueues`, denied until the
  application defines them on the `Gate`. Writes also refuse a request that a browser sent from
  another origin (`Sec-Fetch-Site`, else `Origin` against `Host`), on top of the application's
  CSRF middleware.
- `QueueStats` and `RecordingJobHandler`: per-minute runs, failed runs and duration in any
  cache store, written in batches at most every 5 seconds; the last 60 minutes in the API.
- Prometheus gauges `nimbus_queue_pending`, `nimbus_queue_delayed`, `nimbus_queue_running`
  and `nimbus_queue_failed` by queue, read only at scrape time (`metrics()`).
- Needs the `pushinbr/nimbus` release that adds `InspectableQueue`; the release raises the
  constraint.
