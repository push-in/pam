- `pam vendor/bin/phpstan`, `pam vendor/bin/rector` and `pam lint` work in a
  project that also has the package a tool bundles (a Laravel app with Reverb
  has `react/promise`): PAM no longer preloads the project's Composer autoload
  before a script whose real path is inside the project's `vendor-dir` (a
  Composer bin proxy and the file it includes) or before a phar (`.phar`, or a
  stub with `__HALT_COMPILER();`). These scripts bootstrap themselves, as under
  `php`. The preload marked the shared autoload `files` identifier as loaded,
  so the tool's prefixed copy was skipped and an unqualified call reached a
  global function of the same name (`Cannot access offset of type
  ...AnalyserResult`). This also covers the parallel workers the tool starts
  with `PHP_BINARY`, which `PAM_EXEC_ISOLATED` did not reach. Application
  scripts (`index.php`, `artisan`) keep the preload.
  The runtime's PSR-3 adapter (`Pam\Observability\Logger`, which Nimbus binds
  to `Psr\Log\LoggerInterface`) is now declared on first use instead of only
  when `psr/log` was already loaded before the runtime prelude, so
  `pam vendor/bin/phpunit` and `PAM_EXEC_ISOLATED=1 pam exec` also get it.
