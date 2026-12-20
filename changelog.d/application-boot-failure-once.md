- **Fixed:** `pam start --workers N` (and the default worker count) reports an application whose
  boot fails once and stops, with exit code 70. When the boot threw or hit a fatal error in the
  post-boot zygote, the zygote fell back to pre-boot forking and every worker booted the application
  again: N + 1 copies of the same stack trace, interleaved, before PAM-E004. Now the zygote tells
  the master that the application failed (a message of its own, apart from the fallback), and the
  master starts no worker. A reload (`SIGHUP`) whose boot fails keeps the running generation, as
  before, without booting the new one in every worker. The pre-boot fallback stays for its other
  reasons: connections or pipes left open by the boot, a `beforeFork` hook that fails, a script that
  starts no server, more than one thread, runtime pools. An application that can only boot inside a
  worker sets `PAM_PREFORK_BOOT=engine`.
- **Fixed:** PAM-E004 for a worker that exits with PHP's 255 before readiness (`--workers 1`, and
  the `PAM_WORKERS` cluster) says the application failed while booting, and its Fix line points to
  the error printed above instead of `pam doctor`, which cannot show it.
