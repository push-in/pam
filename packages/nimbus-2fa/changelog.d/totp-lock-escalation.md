### Security

- Locks of a subject no longer renew forever with the same length (CWE-307). Ten wrong codes
  locked the subject for 15 minutes and reset the count, so someone who knew the password got
  10 more guesses every 15 minutes: 960 a day, about 65% chance to pass the second factor in a
  year. Each lock in a row now lasts twice as long as the one before, up to `$maxLockSeconds`
  (24 hours by default), and only a right code ends the series: at most 70 codes are checked
  in the first day and 10 a day after that. The series is stored in
  `two_factor_credentials.lock_count`: publish and run the new `add_two_factor_lock_count`
  migration (`TwoFactorLockCountMigration`). Until it runs, every lock lasts `$lockSeconds`,
  as before.

### Added

- `TwoFactor` takes `maxLockSeconds` (the longest lock, `86_400` by default; at least
  `lockSeconds`) and `onLocked`, a `Closure(string $subject, int $lockedUntil, int $lockCount)`
  that runs once per lock, after it is stored, so the application can tell the owner that
  someone who knows the password is guessing codes. The README shows how to bind it.
