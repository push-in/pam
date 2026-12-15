# PAM PHP Runtime for Android

This builder produces the static PHP Embed runtime shipped with Pam Native.
It downloads the official PHP source archive, validates its pinned SHA-256,
applies the smallest Android portability patch, and cross-compiles with the
pinned Android NDK.

```bash
export ANDROID_HOME="$HOME/Android/Sdk"
./runtime-builder/android/build.sh --php 8.5 all
```

Available releases and their official source checksums are pinned in
`runtime/catalog.json`. PHP 8.4 and 8.5 can coexist:

```bash
./runtime-builder/android/build.sh --php 8.4 all
./runtime-builder/android/build.sh --php 8.5 all
```

`all` builds `arm64-v8a`, `armeabi-v7a`, `x86` and `x86_64`; one ABI can be
named instead (`./runtime-builder/android/build.sh --php 8.5 armeabi-v7a`).

On the 32-bit ABIs (`armeabi-v7a`, `x86`) PHP keeps 64-bit integers
(`PHP_INT_SIZE` 8, as on the x32 ABI), so PHP code and the PAM Native bridge
see the same integers on every device. `patches/0002-android-32-bit-php-integers.patch`
enables 64-bit `zend_long` on 32-bit Android, keeps it 8-byte aligned on x86
(Zend stores flags in the low bits of `Bucket` offsets), and replaces the
32-bit i386/ARM assembly paths that assumed a 32-bit `zend_long`.

OPcache is built as a bytecode cache only, on every ABI (PHP 8.5 line; the 8.4
line ships without OPcache). The PAM Native host turns the JIT off at startup
(`opcache.jit=disable`, `opcache.jit_buffer_size=0` in pam-native's
`android/app/src/main/cpp/pam_android_bridge.cpp`), so the build leaves the JIT
compiler out (`--disable-opcache-jit`), along with the 2 MiB-aligned
huge-code-pages stub (`--disable-huge-code-pages`) that only padded the app's
native library. Together they take about 1.5 MB off the arm64 library of every
app. The build fails if either comes back.

Each ABI directory also gets a `THIRD-PARTY-NOTICES` file with the license
texts of what `libphp.a` holds: PHP (with its `README.REDIST.BINS`, which
covers the bundled PCRE2) and every library PHP bundles under its own license
that this build compiled, as `scripts/php-bundled-third-party.sh` finds them in
the object files. It is written by `scripts/third-party-notices.sh`, with the
license gate of the desktop archives, so a newly bundled library without a
component in `c/tools/third-party.tsv` stops the build. Every app links
`libphp.a`, so PAM Native copies these texts into the app's own notices;
`scripts/package-android-runtime.sh` refuses a runtime without the file.

The resulting `runtime/android/<php-version>-r<revision>/<abi>` directories are
release inputs and stay out of Git. Release automation must archive them,
publish a SHA-256 manifest, and sign that manifest. No unverified third-party
PHP binary is accepted by the Pam build.

The MVP runtime intentionally keeps networking and storage in Android native
modules. Its PHP extension set is: Core, date, PCRE, ctype, filter, hash, JSON,
Phar, random, Reflection, session, SPL, standard, and tokenizer.
