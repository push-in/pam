- **Security:** `pam composer` no longer treats the Composer 2.2 LTS line as up to date: a 2.2.x
  Composer is below the 2.11.4 floor and gets `PAM-W003`, like any older Composer. The 2.2 line
  only exists for PHP older than 7.2.5 and its support ends on 2026-12-31: the warning comes
  ahead of that date, so projects can move before the line stops getting fixes. A 2.2.x
  `composer` on `PATH` is passed over for a verified copy, a cached 2.2.x copy updates with
  `composer self-update --2` (a plain self-update keeps a stored `2.2` channel), and the
  warnings name that command.
