- **Security:** on macOS, a connection the application's boot opened on the fd number of a TCP or
  UDP socket the process inherited (one its supervisor passed, closed by the boot) is no longer taken
  for the inherited socket. macOS's `fstat()` gives those sockets no device nor inode, so the boot
  snapshot named them by their fd number only, and the `PAM_WORKERS` cluster and the post-boot
  zygote let every worker share that connection, which Linux already prevented. Such a socket is
  now named by its family, type and local and peer addresses: the cluster closes the connection
  before forking, and `pam start --workers` boots the application in each worker. A stdout or stderr
  that is such a socket is recognized the same way.
