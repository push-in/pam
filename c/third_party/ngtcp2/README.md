# ngtcp2 (vendored)

QUIC (RFC 9000) for `c/src/h3.c`: `lib/` and the OpenSSL QUIC TLS backend
(`crypto/shared.*`, `crypto/ossl/ossl.c`, `crypto/includes/`) from the official
ngtcp2 v1.26.0 release tarball (`ngtcp2-1.26.0.tar.xz`, sha256
`7804aa0fa1c39942ba322a90805824c37231f7675b08d0c3cc4332858a7b085e`), unmodified; build files, examples and the
other crypto backends are left out. `c/mk/h3.mk` compiles them with the core's
flags (PGO/LTO) when the OpenSSL headers are 3.5 or newer. License: MIT, see
`COPYING`.
