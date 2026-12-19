- **Fixed:** `Pam\Task\ProcessPool` now puts every child in its own process
  group, as documented, so a timeout kills the whole tree (`sh -c`, `npm run`,
  hooks) instead of only the direct child; before, `posix_setpgid()` ran after
  `exec` and always failed, and grandchildren outlived the timeout. `run()` on
  the request Fiber spawns through the runtime's native process operation (the
  one behind `Pam\Process\Command`), and other callers (futures, CLI scripts)
  through `setsid(1)` when it is on `PATH`; macOS has no `setsid(1)`, so there
  the group stays best effort outside the request Fiber. Processes the command
  leaves in its group are killed when it exits, like `Command::run()`.
  `maxOutputBytes`, the truncation flags and `terminationGrace` behave as
  before on both paths. The native process operation gains
  `terminationGraceMs`, `drainOverflow` and the `stdoutTruncated` /
  `stderrTruncated` result fields; `Command::run()` is unchanged.
