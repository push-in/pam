- Build: the Linux builds take the timezonedb extension (still 2026.6, the same sources) from
  its repository, `php/pecl-datetime-timezonedb`, at the commit of its release tag, pinned by
  SHA-256, instead of from pecl.php.net, which the "Sunset PECL" RFC would make read-only in
  2027 and shut down in 2028. `scripts/check-timezonedb-release.py` reports a newer release tag,
  or a pinned commit that is not the tag's.
