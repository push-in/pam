- **Added:** `Pam\WS\RoomEmitter::except(string ...$socketIds)` leaves the named
  sockets out of a room emit, on this worker and, through the Redis Streams or
  NATS adapter, on the other workers and nodes:
  `$ws->to('orders.7')->except($socket->id)->emit('order.status', $data)`. It
  returns a new emitter, so the one it was called on still reaches every socket.
  A worker on an older runtime that reads the event from the adapter ignores the
  exclusion, and its sockets in the room get the event.
