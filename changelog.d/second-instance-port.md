- A second `pam` on the port of one that is already serving stops with `PAM-E008`
  (exit 70), as in PAM 2.2.28, in `pam script.php`, `PAM_WORKERS=N` and
  `pam start`. From 2.2.29 to 2.2.33 it started without an error and the kernel
  split the connections between the two, because every listener had
  `SO_REUSEPORT`. A single-process server no longer sets `SO_REUSEPORT`, and a
  cluster checks the port with a bind without it before its workers listen. A
  busy port in `pam start` is now `PAM-E008` instead of `PAM-E004`.
