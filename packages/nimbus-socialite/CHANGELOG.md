# Changelog

All notable changes to `pushinbr/nimbus-socialite` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.4 - 2026-12-30

### Security

- The `SocialLogin` routes answer `Cache-Control: no-store` and `Pragma: no-cache`, as RFC 6749
  section 5.1 requires (CWE-525). With `bindStateToClient: false` the callback sets no cookie, so
  a `ResponseCacheMiddleware` on the routes stored the token response: repeating the callback
  URL, which leaks through history, proxy logs or `Referer`, returned the same login token with
  `x-cache: HIT`. The start route, which carries a fresh state, is not cached either.

## 0.8.3 - 2026-12-16

### Fixed

- The README's "Start here" imports what it uses (`SocialLogin`, `RedisOAuthStateStore` and `AuthRoutes`). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.

## 0.8.2 - 2026-12-11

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

## 0.8.1 - 2026-12-10

### Documentation

- The README and `docs/nimbus/autenticacao.md` warn against finding the user by the provider's
  e-mail address alone (account takeover through an unverified or tenant-set address) and show a
  reference `SocialUserResolver`: identities by `(provider, id)`, e-mail linking only when the
  provider verified the address, is trusted for its domain and the account verified it too.
  The resolver is tested in `tests/Fixtures/ReferenceSocialUsers.php`.
- `DatabaseOAuthStateStore::prune()` should run daily.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\Auth\OAuth` and `Nimbus\Redis\RedisOAuthStateStore` from `pushinbr/nimbus`.
