### Security

- The debug panel no longer shows the arguments of an exception's stack frames (CWE-532).
  PAM's runtime keeps them in traces (`zend.exception_ignore_args` is off, strings up to
  15 bytes), so a password or token passed to the failing call appeared unmasked next to
  the masked headers and bodies. Frames keep their file, line and function.
