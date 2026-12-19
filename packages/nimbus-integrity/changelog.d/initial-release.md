### Added

- First release: server-side verification for the `pam-native-integrity` plugin.
  `IntegrityNonces` issues one-time nonces (SHA-256 keys in the application cache, spent with
  an atomic `add()`); `PlayIntegrityVerifier` decodes Play Integrity tokens with
  `decodeIntegrityToken` (service account JWT signed with `openssl_sign()`, no Google SDK) and
  checks the package, the request hash, the token age and the verdicts against a
  `PlayIntegrityPolicy`; `AppAttestVerifier` attests App Attest keys and checks their
  assertions over `jewei/app-attest-php`, keeping keys and counters in `app_attest_keys`
  (`AppAttestKeysMigration`) with a compare-and-set counter; the `integrity:<purpose>` route
  middleware (`RequireIntegrity`) lets a request through only with a proof bound to its body,
  answers 401 otherwise and logs the reason without tokens, nonces or bodies.
