- **Changed:** the Octane comparison (`benchmarks/octane/run.sh`) records each
  server's CPU time per round, as cores in use and CPU microseconds per
  request, and runs the dynamic scenarios a second time with every server on
  one CPU. With one worker, FrankenPHP serves HTTP on a second core, so the
  published results now show both cases next to each other. The exported CSV
  gains `server_cpuset`, `server_cores` and `cpu_us_per_request`.
