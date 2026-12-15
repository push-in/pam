- **PAM Native:** the PHP 8.5 Android runtime is built without the OPcache JIT and without the
  huge-code-pages stub, on every ABI. The PAM Native host already turned the JIT off at startup, so
  it was dead code, and the stub's 2 MiB-aligned section padded every app's native library with
  zeros. OPcache stays on as the bytecode cache. An empty app's arm64 library goes from 9,708,368
  to 8,213,568 bytes, and to 7,605,696 bytes with the packed relocations of the next PAM Native
  release. PHP behaviour does not change.
