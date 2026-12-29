- **Fixed:** a native handler (`Pam\Http\Server::createNative()`) that prints a
  large body without `flush()` no longer holds it whole in the worker's memory.
  Symfony's `BinaryFileResponse` (an `fwrite()` loop on `php://output`),
  `readfile()`, `fpassthru()` and long `echo` loops answered 500 with
  `Allowed memory size … exhausted` once the body passed `memory_limit`, and a
  `readfile()` of a file larger than `memory_limit` stopped the whole worker
  with PHP's hard memory limit. Once 1 MiB is printed, the response now starts
  as a chunked one (HTTP/2 data frames), as after a `flush()`. The headers
  leave with the first chunk, and each later chunk waits for a slow client.
  Bodies under 1 MiB keep `content-length`, and `header()` after them still
  counts. `PAM_OUTPUT_STREAM_BYTES` sets the size (`0` turns it off). A body
  larger than `maxResponseBytes` (256 MiB) is still cut (board #1482).
