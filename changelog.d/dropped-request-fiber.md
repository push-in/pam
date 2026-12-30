- **Fixed:** a request dropped because it caught every cancellation and waited
  again (`catch (\Throwable)` around a wait) frees its Fiber right away. Its own
  stack refers to it, so it stayed allocated, about 336 KiB of address space
  each, until the next cycle collection, up to 256 requests later, and that
  collection ran its `finally` blocks in the middle of other work, printing to
  the server's output. The worker now logs a warning with the file and line of
  the wait.
