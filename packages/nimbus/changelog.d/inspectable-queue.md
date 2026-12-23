### Added

- `Nimbus\Jobs\InspectableQueue` (push-in/pam-team#1039, from push-in/pam#247): read access to a
  durable queue for dashboards and metrics. `counts($now)` returns a `QueueCounts` (pending,
  delayed, running, failed) and `jobs($state, $now, $limit)` lists up to 1,000 `QueuedJob`s of
  one `QueuedJobState` (`Pending`, `Delayed`, `Running`), oldest first, without reserving or
  changing them. A `QueuedJob` carries the job name, attempts, availability, lease and last
  failure class, never the payload. It extends `FailedJobRepository`. `DatabaseJobQueue`
  implements it with four `COUNT` queries and one bounded `SELECT` that reads only the first
  192 bytes of each payload. A reservation whose lease expired counts and lists as pending.
- `JobCodec::nameOf($encoded)`: the job name from the head of an encoded job, without decoding
  the payload or loading the job class; `null` for anything `encode()` did not write.
