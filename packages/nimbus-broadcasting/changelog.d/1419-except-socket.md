### Fixed

- `PamSocketBroadcaster` leaves the event's `socket` (`exceptSocketId`) out of the room, as the Pusher
  and Redis drivers do, through `Pam\WS\RoomEmitter::except()` (`pam` 2.2.45 or later). With an older
  `pam`, the socket still gets the event, and one `E_USER_WARNING` per process says so. An `emit`
  closure passed to the constructor gets the excepted socket id as a fourth argument.
