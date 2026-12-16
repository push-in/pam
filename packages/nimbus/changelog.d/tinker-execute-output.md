### Fixed

- `bin/nimbus tinker --execute=<code>` and the `tinker --execute` console command print what the
  code prints (push-in/pam-team#827). The output of `echo` or `print_r()` went to a buffer that
  nobody read, and a statement without a value printed `Psy\CodeCleaner\NoReturnValue`. Now the
  code's output comes first, then the value of the last expression, if there is one. The new
  `Tinker::execute($app, $code, $output)` does this for both entry points.
