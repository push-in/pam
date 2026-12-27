### Fixed

- `RequestTracer` checks `PAM_TASK_WORKER` when a request arrives, not when `Telemetry::install()`
  runs (push-in/pam-team#1286). PAM 2.2.43 forks the task worker from a process that already
  booted the application without that variable, so every tick of `pam start --task-workers`
  became a `POST` request span. The worker id and task-worker fix of `nimbus_worker_resident_memory_bytes`
  comes with pushinbr/nimbus.
