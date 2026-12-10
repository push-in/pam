### Fixed

- `Nimbus\Testing\TestCase` pops the error handlers that booting the application pushed (as
  `pushinbr/nimbus-view` does for template warnings) after each test. PHPUnit 11 restores the
  handler stack it saw before every test and reported each such test as risky ("did not remove
  its own error handlers").
