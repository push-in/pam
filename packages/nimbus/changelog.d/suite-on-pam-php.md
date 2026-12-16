### Fixed

- The package's own test suite passes on the PHP of PAM (`pam vendor/bin/phpunit`), as it does
  on a plain PHP (push-in/pam-team#784). Under PAM the stand-ins of `tests/runtime.php` do not
  load, and 68 tests failed: they read members that only the stand-ins have
  (`Telemetry::$entries`, `Table::$available`), and the account routes shared one auth throttle
  in a process-wide PAM shared table. The tests now read the Telemetry records from the error
  log, and choose shared tables through an internal Nimbus seam.
