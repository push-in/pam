### Fixed

- `RequestMetrics` reads the worker id and `PAM_TASK_WORKER` while a request runs, not when it
  is constructed (push-in/pam-team#1286). Since PAM 2.2.43 forks the workers from a process that
  already booted the application, every worker wrote `nimbus_worker_resident_memory_bytes` under
  the pid of that process, so `nimbus_workers` stayed at 1 and the RSS panels showed whichever
  worker wrote last, and the ticks of a `--task-workers` worker were counted as HTTP requests in
  `http_server_request_duration_seconds`. Each worker now reports under its `PAM_WORKER_ID`, and
  a task worker reports its memory after each tick (without a request duration), so
  `nimbus_workers` matches `pam_cluster_workers`.
