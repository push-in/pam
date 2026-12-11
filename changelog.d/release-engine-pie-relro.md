- **Security:** the Linux x86_64 engine (`libexec/pam-engine`, the process that
  serves HTTP) is a position-independent executable with full RELRO, so ASLR
  moves its code and its GOT is read-only once it runs; 2.2.29 to 2.2.34
  linked it at a fixed address with lazy binding. The aarch64 `lib/libgd.so.3`
  is linked with `-z now` too, and packaging refuses an engine, `libphp.so` or
  source-built library without this hardening. Each command starts about 1 ms
  later.
