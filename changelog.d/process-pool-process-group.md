- **Fixed:** a `Pam\Task\ProcessPool` timeout now kills the whole process tree
  (`sh -c`, `npm run`, hooks) instead of only the direct child; before,
  `posix_setpgid()` ran after `exec` and always failed, and grandchildren
  outlived the timeout. `run()` on the request Fiber spawns through the
  runtime's native process operation (the one behind `Pam\Process\Command`):
  the child gets its own process group, the timeout signals the group, and
  processes the command leaves in it are killed when it exits, like
  `Command::run()`. Other callers (futures, CLI scripts) keep the child in the
  caller's process group, so Ctrl+C and a closed terminal still reach it; on
  timeout the pool signals the child and every descendant it finds (`/proc` on
  Linux, `ps` elsewhere), also the ones re-parented during the grace period.
  `maxOutputBytes`, the truncation flags and `terminationGrace` behave as
  before on both paths. The native process operation gains
  `terminationGraceMs`, `drainOverflow` and the `stdoutTruncated` /
  `stderrTruncated` result fields; `Command::run()` is unchanged.
