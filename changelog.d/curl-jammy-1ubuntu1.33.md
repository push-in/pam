- **Security:** the x86_64 engine's libcurl is built from Ubuntu's
  `7.81.0-1ubuntu1.33` source package (was `1ubuntu1.32`), published to
  jammy-security on 2026-12-28. It completes the fix for CVE-2026-8932: with
  `1ubuntu1.32`, a transfer whose client certificate type, private key, key
  type, key password or key blob differed from an earlier one could still
  reuse that transfer's TLS connection, because the connection match did not
  compare those fields. The `.debian.tar.xz` hash is the one in
  jammy-security's `Sources` index, checked through its signed `InRelease`.
