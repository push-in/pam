- **Security:** the iOS and tvOS PHP runtimes and the PHP of the macOS engine
  link PCRE2 10.50 instead of the 10.44 copy bundled in php-src, as the Android
  runtimes do, so the runtime revision moves to `8.5.14-r2` and `8.4.29-r2`
  (`runtime-ios-8.5.14-r2` and `runtime-ios-8.4.29-r2`). 10.45 to 10.50 fix
  out-of-bounds writes in pattern compilation and matching (among them
  GHSA-x6q9-rrjj-fq64 and GHSA-x6g7-56qr-5xwv) that `preg_*` reaches when an
  app builds a pattern from user input. PCRE2 is built without JIT from the
  same pinned, SHA-256-checked source (`c/tools/build-pcre2.sh static`) and
  goes inside `PamPhp.xcframework`'s `libphp.a` and the macOS `libphp.dylib`,
  so apps and pam-native link them as before. The macOS build runs a regex
  contract in the runtime it produced, and its THIRD-PARTY-NOTICES now list
  PCRE2.
