- **Security:** a WebSocket client's invalid messages no longer flood the log. A message that is
  not JSON, not a JSON object, has no `event`, names an event with no handler, carries an
  acknowledgement id that is neither a string nor an integer, or is binary with no binary handler
  is the client's error: it gets the `error` event as before, and the log gets one `warning`
  (`Invalid WebSocket message`) instead of an `error` (`Unhandled WebSocket exception`). The event
  name in that line is cut to 128 bytes, where a 900 KB name made a 900 KB line. The 11th such
  message within 60 s closes the socket with 1008 (policy violation, reason `too many invalid
  messages`) and logs one more `warning`; nothing the client sends while the close completes is
  logged. Before, four unauthenticated sockets wrote 104 MB of `error` lines in 1.2 s, and a
  socket stayed open through any number of them. An exception thrown by the application's own
  handler is still an `error` line, and does not count.
