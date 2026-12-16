### Fixed

- `bin/nimbus tinker` opens its prompt under PAM (push-in/pam-team#813). PsySH forks its input
  loop when pcntl and posix exist, and the child calls `cli_set_process_title()`, which PAM's
  `embed` SAPI does not define, so the shell died before the first prompt with "Call to undefined
  function cli_set_process_title()". Without that function the shell now runs in-process
  (`usePcntl: false`); the new `Tinker::configuration()` returns the PsySH configuration.
