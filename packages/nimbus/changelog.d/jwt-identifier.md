### Security

- `JwtCodec` identifies a JWT without `jti` by the hash of its signed `header.payload`
  instead of the whole token (push-in/pam-team#767). The same signature has several encodings
  (non-zero padding bits in the last base64url character, characters outside the alphabet that
  firebase/php-jwt skipped, `s` and `n - s` in ES256/ES384), and each gave another
  `tokenIdentifier`: a revoked identity provider token was accepted again with its signature
  written another way. `verify()` now refuses segments outside the base64url alphabet.
  `BearerTokenAuthenticator` and `JwtAuthenticator` still honour revocations stored under the old
  identifier until they expire, for every encoding of the revoked token's signature; code that
  checks a `TokenRevocationStore` itself should revoke such tokens again.
