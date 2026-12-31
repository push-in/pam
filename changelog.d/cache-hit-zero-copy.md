- **Performance:** a response cache hit sends the bytes of the cache entry
  itself instead of copying the whole body into a new buffer for every
  response (17,000 of the 30,000 instructions of a 16 KiB hit). The entry
  stays alive until the last response that sends it is written, even when it
  is purged, evicted or replaced meanwhile. The `server-timing`, `age` and
  `x-request-id` headers of every response are formatted without `printf`.
