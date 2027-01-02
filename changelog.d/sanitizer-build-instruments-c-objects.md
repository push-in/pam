- **Fixed:** the ASan + UBSan build of the C core (`make -C c asan`) compiles
  pam's own code with the sanitizers again. Since 2.2.29 only its link line
  carried `-fsanitize`, so the sanitizer jobs checked calls into the C library
  and nothing else; `scripts/check-sanitizer-objects.sh` now refuses such a
  build.
