### Fixed

- README: `pam start` runs one worker per core by default, so a socket misses most events without a
  WebSocket adapter; "Start here" now shows the whole line that registers `Pam\WS\RedisStreamsAdapter`,
  which works with the official `pam` builds from 2.2.44.
