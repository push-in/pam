### Fixed

- `JwtCodecTest` passes with firebase/php-jwt 7.3, which refuses an ES256/ES384 signature
  that is not the fixed-width `R || S` (RFC 7518, section 3.4) before Nimbus sees it
  (push-in/pam-team#811). A re-encoded signature must now be refused or keep the original's
  `tokenIdentifier`, never get a new one. `JwtCodec` itself is unchanged.
