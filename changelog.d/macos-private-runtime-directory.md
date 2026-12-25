- **Security:** on macOS, another local user could create `/tmp/pam-<uid>` before
  `pam start` and make every emulated abstract socket fail (worker balancing,
  shared tables). The private runtime directory behind those sockets and the
  emulated eventfds is now `pam-<uid>` in the per-user temporary directory
  (`confstr(_CS_DARWIN_USER_TEMP_DIR)`), then `$TMPDIR`, then `/tmp`. A candidate
  whose path leaves no room for a socket address is skipped, never truncated, and
  each refused candidate is reported once on stderr. Linux is unchanged.
