- **Security:** the Linux x86_64 release no longer ships libheif and its codecs (`libheif.so.1`,
  `libde265.so.0`, `libx265.so.199`, `libnuma.so.1`; 17 MB of `lib/`). PHP has no HEIF function,
  so libgd's HEIF code was never linked into the static engine and nothing loaded them, but they
  sat in every installation with Ubuntu jammy's versions, whose security fixes (10 for libheif,
  14 for libde265) ship only through Ubuntu Pro. `c/src/static_lazy.c` drops its `heif_*`
  trampolines: should a PHP release start calling libgd's HEIF code, the link fails instead of
  `pam` aborting on a missing library. AVIF is unchanged (`imageavif()`,
  `imagecreatefromavif()`, `imagecreatefromstring()`).
