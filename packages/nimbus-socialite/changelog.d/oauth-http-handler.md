### Added

- `OAuthHttpHandler`: a Guzzle handler, and `OAuthHttpHandler::client()` for the `httpClient` of a
  league/oauth2-client provider, that sends the code exchange and the profile request through
  the Nimbus HTTP client. Inside PAM a social login no longer blocks the worker while the
  provider answers: on one worker, `GET /api/ping` answered in 0.6 ms while a callback waited
  2 s on the provider, against 1.7 s with the provider's own Guzzle client
  (`tests/nimbus/social-login-nonblocking.sh`). `Http::fake()` answers the provider in tests.
  Outside PAM, and for requests that need a proxy, a client certificate, a CA file, a stream,
  HTTP/2 or compression, Guzzle's handler sends them as before.
  `guzzlehttp/guzzle` (`^7.0 || ^8.0`) is now a direct requirement; it already came with
  league/oauth2-client.
