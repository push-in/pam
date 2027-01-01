- **Performance:** with TLS on helper threads (the default when a worker has
  three or more CPUs), each keep-alive request costs two system calls less:
  a helper stops reading a socket once a read comes back short, instead of
  reading again only to get `EAGAIN`.
