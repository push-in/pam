- **Fixed:** on a busy macOS machine, `pam start --workers N` no longer fails now
  and then with PAM-E004 ("the PHP zygote has 2 threads"): the zygote's thread
  check takes the number of libdispatch workers from the kernel instead of
  recognising each worker by where it is, which missed one that was between
  two queue items or not yet scheduled.
