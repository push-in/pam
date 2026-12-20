- **Fixed:** outside a request (`pam script.php`, boot code), `File::read()` of
  a directory returned `""` with a PHP notice instead of throwing, and a missing
  file or directory in `File::read()`/`File::write()` printed a PHP warning
  before the `RuntimeException`. The blocking fallback now fails like the
  native operation inside a request: a `RuntimeException` ("cannot read
  <path>: Is a directory", "cannot inspect <path>: No such file or directory",
  "cannot write <path>: …"), and no notice or warning.
