# Changelog

All notable changes to `pushinbr/nimbus-queue-dashboard` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## Unreleased

## 0.8.2 - 2026-12-02

First release.

### Added

- `QueueDashboard`: registry of `Nimbus\Jobs\InspectableQueue` instances with counts by state,
  job lists without payloads, failed-job retry and forget (single and bulk, up to 1,000 per call).
- JSON API through `routes()`, mounted as an admin panel tool (`admin()`, needs
  `pushinbr/nimbus-admin`) or standalone (`mount()`). Abilities `viewQueues` and
  `manageQueues`, denied until the application defines them.
- `QueueStats` and `RecordingJobHandler`: per-minute runs, failed runs and duration in any
  cache store, written in batches at most every 5 seconds; last 60 minutes in the API.
- Prometheus gauges `nimbus_queue_pending`, `nimbus_queue_delayed`, `nimbus_queue_running`
  and `nimbus_queue_failed` by queue, read only at scrape time (`metrics()`).
