- **Fixed:** a script whose output can no longer be written (stdout is a
  closed pipe, as in `pam script.php | head -c1`) stops with exit status 255,
  as with the PHP CLI. It exited 0 when run from a file and 70 with `pam -r`.
  With `ignore_user_abort(true)` the script now goes on after the failed write
  instead of retrying it forever.
