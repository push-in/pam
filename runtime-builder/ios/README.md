# PAM PHP runtime for iOS

Run this builder on macOS with Xcode selected:

```bash
runtime-builder/ios/build.sh --php 8.5 all
```

It verifies the PHP source against `runtime/catalog.json`, cross-compiles PHP
Embed and the PAM C engine for an arm64 device plus arm64/x86_64 simulators,
and creates reproducible `PamPhp.xcframework` and
`PamNativeEngine.xcframework` bundles under `runtime/ios/<runtime-id>/`.

OPcache is linked statically (PHP 8.5 core) without JIT, which iOS code
signing forbids. A cross build cannot run OPcache's shared memory probes, so the
builder declares the `mmap(MAP_ANON)` model iOS supports and fails if a slice
lacks it, lacks the file cache or carries JIT. The host enables OPcache with a
persistent file cache in `Library/Caches`.

PCRE2 is not the `ext/pcre/pcre2lib` copy inside php-src, which lags PCRE2's
security releases (PHP 8.5.14 and 8.4.29 bundle 10.44). Every slice (iOS,
tvOS and the macOS engine) builds the PCRE2 pinned in
`c/tools/build-static-php.sh` (`PCRE2_VERSION`, checked by SHA-256) with
`c/tools/build-pcre2.sh static`, the same build as the Android runtime's:
the 8-bit library, Unicode on, no JIT and hidden symbols. PHP is configured
`--with-external-pcre` against it, and the build fails if configure falls back
to the bundled copy or turns the PCRE JIT on. The iOS and tvOS `libphp.a` take
PCRE2's objects in, so `PamPhp.xcframework` stays one library (the build
fails if it still holds a `pcre2lib` object), and `pcre2.h` sits next to
`ext/pcre/php_pcre.h`, which includes it. The macOS `libphp.dylib` links it
statically, and the build then runs `runtime-builder/smoke/pcre.php` in it:
`PCRE_VERSION` must be the pin and the usual `preg_*` behaviour must hold.

The iOS and tvOS slices compile php-src's bundled lexbor with its Unicode
encodings only (`-DLXB_ENCODING_UTF8_ONLY`, see `runtime-builder/lexbor/`):
without `ext/dom`, nothing uses the 36 legacy encodings, and their ~1 MB of
tables would otherwise stay in every app. The build fails if the patch stops
applying, if a slice enables `ext/dom`, or if `nm` finds a member of `libphp.a`
other than lexbor's own encoders referencing a legacy encoding. The macOS SDK
keeps every encoding.

The runtime has no CLI, network stack or dynamic extensions. Platform services
remain implemented by PAM Native modules. Xcode with its command-line tools (clang) is required.
