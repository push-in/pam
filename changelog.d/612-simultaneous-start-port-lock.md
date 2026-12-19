- Two `pam` started at the same instant on one port no longer both serve it,
  or both fail: with `PAM_WORKERS=N` or `pam start`, both could pass the
  free-port check before either listened, then split the connections; a
  single pam could see both `listen()` calls fail at once (`SO_REUSEADDR`), so
  neither served. A per-user lock on the address, taken before the check or
  the bind, lets one serve and stops the other with `PAM-E008` (exit 70). It
  is released when the pam exits, `kill -9` included, and a single pam
  releases it with its listener when it starts draining, so a pam started
  meanwhile serves (Linux: an abstract unix socket
  `@pam/listen/<uid>/<host>:<port>`; macOS: `flock(2)` in the user's temporary
  directory).
