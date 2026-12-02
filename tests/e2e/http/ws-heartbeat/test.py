"""Heartbeat: pings every websocketHeartbeatMs, close 1001 after websocketTimeoutMs of silence."""
import os
import sys

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403
import struct  # noqa: E402
import time  # noqa: E402


def test(host, port):
    alive = Client(host, port)
    alive.expect_event("welcome")
    start, pings = time.time(), 0
    while time.time() - start < 1.6:
        frame = alive.recv_frame(2)
        check(frame.opcode == PING, "only pings expected, got %r" % frame)
        check(len(frame.payload) == 8, "ping payload is 8 bytes")
        stamp = struct.unpack("!Q", frame.payload)[0]
        check(abs(stamp / 1000 - time.time()) < 5, "ping payload is the epoch in ms")
        alive.send_frame(PONG, frame.payload)
        pings += 1
    check(pings >= 5, "pings: %d" % pings)
    alive.send_event("echo", "alive")
    check(alive.expect_event("echo") == "alive", "an answering client stays connected")

    silent = Client(host, port)
    silent.expect_event("welcome")
    start = time.time()
    frame = silent.recv_frame(3)
    while frame.opcode == PING:
        frame = silent.recv_frame(3)
    check(frame.opcode == CLOSE and frame.close_code() == 1001 and frame.close_reason() == "heartbeat timeout",
          "heartbeat close %r" % frame)
    elapsed = time.time() - start
    check(0.6 < elapsed < 2.0, "closed after %.2fs" % elapsed)


main(test)
