- **Security:** the Linux x86_64 engine links PCRE2 10.50 (was 10.49), which
  fixes out-of-bounds accesses in the JIT compiler (GHSA-46fg-xrp3-pq67,
  GHSA-xp6h-2mfg-88g9, GHSA-q9x7-hgmq-fm6m) and in the interpreter
  (GHSA-x6q9-rrjj-fq64). They are reached through a regular expression whose
  pattern comes from user input (`preg_*` with the default `pcre.jit=1`). The
  tarball is pinned by SHA-256 and was checked against Nicholas Wilson's
  signing key listed in PCRE2's `SECURITY.md`.
