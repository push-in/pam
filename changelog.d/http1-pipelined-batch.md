- **Performance:** answers to pipelined HTTP/1.1 requests now leave in one
  write per batch instead of one write per answer. When the client has already
  sent the next request, a small answer (up to 4 KiB) is kept behind the
  earlier ones and the whole batch is written once the server has answered
  everything it has read (or 64 KiB are waiting, or a request waits on PHP).
  With 16 requests in flight this took the `write` system calls from one per
  response to one per batch. A client that sends one request at a time sees
  no change: its answer is written at once, as before.
