- **Fixed:** `pam -r` reports an uncaught exception, an uncaught `Error` (such
  as a call to an undefined function) and a parse error like `php -r` does:
  `PHP Fatal error:  Uncaught …` or `PHP Parse error: …` through the error
  handler, and exit status 255. Before, the first two printed nothing and
  exited 0, and a parse error exited 70 without a message, so a failing
  `pam -r` step in CI or a deploy script passed as a success.
