- Runtime: `pam start --workers N` on macOS no longer fails to boot, now and then, with
  `cannot adopt the listener … (reply: Protocol error)` and `PAM-E004 … exited before readiness`
  after the post-boot zygote fell back to pre-boot forking. The master sent a worker's first spawn
  command while the zygote was still booting; a zygote that falls back exits without reading it,
  and the worker channel left in flight there could take the channel of the next worker with it
  in the Darwin kernel, which then read end-of-file instead of its listener. The master now waits
  for the zygote to boot or fall back before the first spawn. A worker that still reads
  end-of-file there exits with status 75, and the master starts it again (twice per generation at
  most) instead of failing the boot or the reload.
