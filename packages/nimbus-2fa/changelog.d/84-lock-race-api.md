### Added

- `TwoFactor::check()` and `checkRecoveryCode()` return a `CodeCheck` (`Accepted`, `Rejected`,
  or `Locked` when the code was not checked); `verify()` and `useRecoveryCode()` are unchanged.
  `TwoFactor::assertNotLocked()` and `lockedError()` give the `TwoFactorLockedException`
  (an `HttpException` 429 with `retryAfter`, the seconds until the lock ends), and
  `TwoFactorStore::releaseChallengeAttempt()` gives back an attempt whose code was not checked.
- The 429 of a locked subject on the `TwoFactorRoutes` routes carries `Retry-After`.
