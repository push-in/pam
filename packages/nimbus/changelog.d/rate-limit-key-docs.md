### Fixed

- The distributed rate limiting example no longer keys `RateLimitMiddleware` by the raw
  `Authorization` header, which let a client pick a fresh bucket per request; it uses the default
  client-address key and points per-user limits to `auth()->throttle()` (push-in/pam-team#1485).
