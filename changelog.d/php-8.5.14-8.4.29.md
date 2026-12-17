- **Security:** PHP 8.5.14 and 8.4.29, the security releases of 2026-12-17, in place
  of 8.5.13 and 8.4.28: the static x86_64 engine (`c/tools/build-static-php.sh`) and
  the mobile and macOS runtime catalog (`runtime/catalog.json`), from which the
  release builds the Android runtimes and the macOS engine, and the iOS PHP runtime
  workflow publishes `runtime-ios-8.5.14-r1` and `runtime-ios-8.4.29-r1`. Both
  releases fix the same advisories, two of them in OPcache, which every PHP 8.5 engine
  of PAM turns on (the 8.4 mobile and macOS runtimes are built without OPcache):
  shared cache type confusion that can crash a worker (GHSA-846w-7xwm-8x7c,
  CVE-2026-150690) and, in the Linux engines, the only ones built with the JIT,
  JIT memory corruption after a process is terminated during a compilation
  (GHSA-72xx-jh52-448m, CVE-2026-150691). The others: `escapeshellarg()` and
  `escapeshellcmd()` bypass with legacy charsets (GHSA-8w5p-3fr7-83xp,
  CVE-2026-128988) and stale multibyte state that can hang ZTS requests
  (GHSA-m3cg-vcm6-v2vc, CVE-2026-150185), `mysqli`/PDO MySQL escaping bypass with
  gb18030 (GHSA-2pc2-jj6q-5rph, CVE-2026-151070) and mysqlnd over-reads in greeting
  and column definition packets (GHSA-588p-2r25-9crr, CVE-2026-151083), an unbounded
  loop in `DateTimeZone::getTransitions()` (GHSA-2cjx-4p9f-p5vq, CVE-2026-150739),
  session files handler path disclosure in strict mode (GHSA-8mvj-9vcm-2r68,
  CVE-2026-150728), SOAP WSDL schema references that crash PHP (GHSA-m3cq-rxj5-32q9,
  CVE-2026-151055; GHSA-2j6r-mvv5-p6pf, CVE-2026-151056), uninitialized memory from
  PDO Firebird BLOBs (GHSA-jh9v-8282-q3w8, CVE-2026-151112), temporary files left
  behind by aborted requests (GHSA-626f-5vcj-8h2p, CVE-2024-8928), and three in SAPIs
  PAM does not use (Apache module, PHP-FPM status page). The tarballs are pinned by
  SHA-256 and were checked against the release managers' keys in php.net's keyring.
  The aarch64 Linux bundle takes `libphp.so` from packages.sury.org and moves to
  8.5.14 when sury publishes it.
