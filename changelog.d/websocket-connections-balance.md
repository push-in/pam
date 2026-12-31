- **Fixed:** WebSocket connections now count when `pam start` balances new
  connections between its workers (least connections on Linux, accept turns on
  macOS). After the upgrade they counted as nothing, so a worker holding
  thousands of WebSocket clients looked idle and kept getting new connections
  while its siblings had none. They still do not count against
  `maxConnections` (WebSocket connections have `websocketMaxConnections`) and
  do not hold up a drain.
