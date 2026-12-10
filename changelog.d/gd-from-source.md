- **Security:** GD is built from source on both Linux targets: libgd from Ubuntu's 2.3.3-17ubuntu2
  source package (its patch series, CVE-2026-9672 included) without HEIF, and AVIF through
  libavif 1.4.2 with libaom 3.15.3 (encoder) and dav1d 1.5.5 (decoder), all pinned by SHA-256 in
  the new `c/tools/build-gd.sh`. jammy's libavif 0.9.3 (CVE-2025-48174, CVE-2025-48175), libaom
  3.3.0 (5 encoder CVEs) and dav1d 0.9.2 get fixes only through Ubuntu Pro. `lib/` ships one
  `libavif.so.16`, with the codecs inside and only libc and libm as dependencies, instead of
  `libavif.so.13`, `libaom.so.3`, `libdav1d.so.5`, `libgav1.so.0`, `libyuv.so.0` and 14
  `libabsl_*`. On x86_64, `pam` still loads it on the first AVIF call. On aarch64, the shared
  bundle replaces packages.sury.org's `libgd.so.3` with this one (same 250 exported symbols, so
  PHP's `gd.so` loads it unchanged) and so also drops libheif, libde265, libx265 and libnuma:
  11.5 MB of `lib/` become 7.8 MB.
