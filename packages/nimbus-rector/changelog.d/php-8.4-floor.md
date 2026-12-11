### Changed

- Requires PHP 8.4 or later (was 8.2). The test suite already needed PHPUnit 13.5,
  which runs on PHP 8.4.1 and later, so 8.2 and 8.3 were declared but never tested;
  Nimbus itself requires 8.4. Applications on PHP 8.2 or 8.3 keep resolving 0.2.0.
