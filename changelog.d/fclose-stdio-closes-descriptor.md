- `fclose(STDOUT)`, `fclose(STDERR)` and `fclose(STDIN)` in a script (`pam script.php`, `pam -r`)
  close fd 1, 2 or 0, as php-cli does. The constants were copies of the descriptors (what
  `php://stdout` opens outside the CLI SAPI), so a process reading the script's output saw EOF only
  when the script exited, and the next file opened did not take fd 1. A server keeps its standard
  descriptors: one the script closed gets `/dev/null` before the listeners open, and a request
  handler's `fclose(STDOUT)` closes only its copy, as before.
