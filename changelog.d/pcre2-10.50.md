- **Security:** the Linux engines use PCRE2 10.50 (was 10.49), which fixes
  out-of-bounds writes in the JIT (GHSA-46fg-xrp3-pq67, GHSA-xp6h-2mfg-88g9,
  GHSA-q9x7-hgmq-fm6m), in pattern compilation (GHSA-v3wh-xwxv-7vgr,
  GHSA-q7wc-m69v-h7mm, GHSA-x6g7-56qr-5xwv) and in the interpreter
  (GHSA-x6q9-rrjj-fq64). They are reached through a regular expression whose
  pattern comes from user input (`preg_*` with the default `pcre.jit=1`). The
  x86_64 engine links it statically; the aarch64 bundle now ships
  `libpcre2-8.so.0` built from the same source (`c/tools/build-pcre2.sh`, JIT
  on) instead of the build container's packages.sury.org one, which was still
  10.49. The tarball is pinned by SHA-256 and was checked against Nicholas
  Wilson's signing key listed in PCRE2's `SECURITY.md`.
