### Added

- First release: server-side verification for the `pam-native-integrity` plugin.
  `IntegrityNonces` issues one-time nonces (only SHA-256 hashes stored) that every worker of
  `pam start` can spend once: in a PAM shared table by default, or in the application's cache
  (Redis for several servers) when it binds one; `PlayIntegrityVerifier` decodes Play Integrity tokens with
  `decodeIntegrityToken` (service account JWT signed with `openssl_sign()`, no Google SDK) and
  checks the package, the request hash, the token age and the verdicts against a
  `PlayIntegrityPolicy`; `AppAttestVerifier` attests App Attest keys and checks their
  assertions over `jewei/app-attest-php`, keeping keys and counters in `app_attest_keys`
  (`AppAttestKeysMigration`) with a compare-and-set counter; the `integrity:<purpose>` route
  middleware (`RequireIntegrity`) lets a request through only with a proof bound to its body,
  answers 401 otherwise and logs the reason without tokens, nonces or bodies; after `auth()`,
  it spends a nonce bound to the principal's identifier only for that principal. The README
  routes that issue nonces are throttled.
