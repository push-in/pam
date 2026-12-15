- **Fixed:** one-shot runs (`pam -r`, `pam script.php`, `pam artisan`) no longer
  die with `opcache.file_cache must be a full path of an accessible directory`
  (exit 254) when the cache directory cannot be created or written, as with a
  read-only `HOME` (`docker run --read-only`, the `nimbus-skeleton` image health
  check, systemd `ProtectHome=`); they run without the OPcache file cache.
  Affected 2.2.29 to 2.2.38.
- **Security:** the OPcache file cache of one-shot runs is used only in a cache
  directory of the user running `pam` that nobody else can write, and with no
  directory above it, from `XDG_CACHE_HOME` or `HOME` (from `/` for root), that
  another user could swap. PHP loads cached opcodes without checking who wrote
  them, so a cache directory another user could write (a shared `HOME=/tmp`,
  `sudo -E pam` with a user's `HOME`) ran that user's code.
