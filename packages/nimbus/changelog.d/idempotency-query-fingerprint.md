### Fixed

- `IdempotencyMiddleware` treats the query string and the `Content-Type` as part of the request
  a key stands for (push-in/pam-team#1018). The fingerprint covered the method, the path and the
  body only, and `Request::$path` carries no query, so `POST /transfers?to=carol&amount=900`
  with the key of an earlier `POST /transfers?to=bob&amount=10` got the stored `201` of the
  first transfer, with `idempotency-replayed: true`, and the second transfer never ran. It now
  gets `409 Conflict` ("Idempotency-Key was reused with another request"), as
  draft-ietf-httpapi-idempotency-key-header §2.4 asks, and so does the same body sent with
  another content type. The query is compared in canonical order, so `?a=1&b=2` and `?b=2&a=1`
  still replay; the content type is compared without case or spaces around its parameters.

  **For applications:** nothing to change. Records stored by an earlier release keep replaying
  as before (method, path and body) until they expire, so retries in flight during the upgrade
  are not refused. A custom `IdempotencyStore` keeps working: the fingerprint is still an
  opaque string, now prefixed with `v2:`.
