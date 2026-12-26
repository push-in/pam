### Added

- `QueueDashboard::admin($panel)` adds the dashboard to the admin panel of
  `pushinbr/nimbus-admin` as its `queues` tool, opened by `viewQueues` (push-in/pam-team#1294).
  The panel's Vue app shows it under Tools: counts, throughput, job lists and, with
  `manageQueues`, retry and forget of failed jobs. `pushinbr/nimbus-admin` is a suggestion, not a
  requirement.
