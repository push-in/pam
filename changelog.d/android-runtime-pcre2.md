- **Security:** the Android PHP runtimes (PHP 8.5 and 8.4, every ABI) link
  PCRE2 10.50 instead of the 10.44 copy bundled in php-src, which PHP 8.5.14
  and 8.4.29 still ship. 10.45 to 10.50 fix out-of-bounds writes in pattern
  compilation and matching (among them GHSA-x6q9-rrjj-fq64 and
  GHSA-x6g7-56qr-5xwv) that `preg_*` reaches when an app builds a pattern
  from user input. The library is built without JIT from the same pinned,
  SHA-256-checked source as the Linux engines (`c/tools/build-pcre2.sh
  static`) and ships as `lib/libpcre2-8.a` next to `lib/libphp.a`, which
  every PAM Native release already links. Each build now runs a regex
  contract in the runtime it produced (`PCRE_VERSION` must be the pin).
