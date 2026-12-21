- **Fixed:** `/ready` of the admin control plane no longer answers 503 for about
  100 ms when `--max-requests` recycles a worker. The master retired the old
  worker as soon as its replacement reported ready, a few milliseconds before the
  replacement published its own Ready state, and a health snapshot taken in
  between counted neither (`readyWorkers 0/1`, or 7 of 8). A load balancer or a
  Kubernetes readiness probe with a failure threshold of 1 could take the node out
  on a recycle. The replacement now takes over once it is counted as Ready; the old
  worker keeps serving until then.
