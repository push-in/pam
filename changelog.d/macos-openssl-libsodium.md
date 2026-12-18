- **Security:** the macOS release's PHP engine links OpenSSL 3.5.10 (was
  3.5.9, the version the Linux engine already ships) and libsodium 1.0.22 (was
  1.0.20). libsodium 1.0.21 fixed `crypto_core_ed25519_is_valid_point()`,
  which PHP exposes as `sodium_crypto_core_ed25519_is_valid_point()`. Both
  sources are pinned by SHA-256 and were checked against their maintainers'
  signatures.
