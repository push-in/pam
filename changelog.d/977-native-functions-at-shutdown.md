- **Fixed:** a script, a server or a worker no longer crashes (SIGSEGV) while
  PHP shuts down when a shutdown function, a destructor or a request Fiber
  still suspended at exit (one whose code kept catching the cancellation)
  calls the runtime's `pam_native_*` functions: they stay registered until the
  engine shuts down, like the shared table and task functions. The e2e suite
  now fails a case whose server dies by a crash signal, even after its last
  check.
