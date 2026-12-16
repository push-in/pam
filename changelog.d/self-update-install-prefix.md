- **Fixed:** `pam self-update` updates the installation that runs it. An
  installation made with `PAM_INSTALL_DIR` and `PAM_BIN_DIR` (as in
  `docs/production.md`) and updated from a shell that no longer exported them
  got a second copy under `~/.local`, printed "PAM update complete", and its
  `pam` kept the old release, so `pam self-update --check` kept offering the same
  version. The update now passes the running release's directory and the `pam`
  link on `PATH` that runs it to the installer; exported variables still win. It
  fails before downloading when those directories are not writable, and fails
  instead of printing "complete" when the `pam` that ran it still runs the old
  release. Installations under a prefix updated by 2.2.39 or earlier: run the
  installer once with `PAM_INSTALL_DIR` and `PAM_BIN_DIR` to reach this release,
  and remove the stray `~/.local/share/pam/v*` copies and `~/.local/bin/pam` link.
