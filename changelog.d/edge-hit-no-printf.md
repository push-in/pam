- **Performance:** the response headers the server adds to every answer
  (`Server-Timing`, `X-Request-Id` and, on a cache hit, `Age`) are written
  without `printf`. The bytes are the same; an edge cache hit costs fewer
  instructions.
