- **Fixed:** in a `pam start` worker, `$_SESSION` is undefined again in a
  request that has not called `session_start()`, as in PHP-FPM and FrankenPHP.
  It used to stay defined (as `[]`) in every request after the first one.
  CodeIgniter 4 stores the previous URL in the session whenever
  `isset($_SESSION)` is true, so every HTML page opened a session, wrote a
  session file and sent a `ci_session` cookie to anonymous visitors. A request
  that suspends keeps the `$_SESSION` it had when it resumes.
