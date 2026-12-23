- Building the runtime from source rides out a download host that refuses
  connections or fails DNS for a while. Every pinned source (the C core's,
  macOS's nghttp2 and brotli, and the Android and iOS runtimes' PHP, OpenSSL
  and libsodium) retries a refused connection for up to five minutes, and the
  last URL of each source retries any error. A 404 before a fallback URL still
  moves on at once. OpenLDAP gets a fallback mirror from openldap.org's list.
  `curl --retry 3` gave up at once on a refused connection, which failed a
  build of the release targets when www.openldap.org went down.
