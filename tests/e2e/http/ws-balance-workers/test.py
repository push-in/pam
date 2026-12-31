"""WebSocket connections count in the balancing between workers
(`pam start --workers 2`).

A worker that accepts a connection while it holds at least two more open
connections than its sibling hands it over (least connections on Linux,
accept turns on macOS). WebSocket connections are long-lived, so a worker
holding many of them is busy even with no HTTP connection open: they count.
Opened one after another and kept open, the sockets stay spread within the
threshold, whatever worker the kernel picks for each new connection. Counted
as nothing (the hash alone), 80 sockets drift further apart by chance.
"""
import os
import sys

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403

SOCKETS = 80
SPREAD = 3  # the threshold of 2, plus one for a count published up to one tick late


def test(host, port):
    clients = []
    held = {}
    widest = 0
    for _ in range(SOCKETS):
        c = Client(host, port)
        pid = c.expect_event("welcome")["pid"]
        clients.append(c)
        held[pid] = held.get(pid, 0) + 1
        counts = list(held.values()) + [0] * (2 - len(held))
        widest = max(widest, max(counts) - min(counts))
    check(len(held) == 2, "sockets on %d workers: %r" % (len(held), held))
    check(widest <= SPREAD, "WebSocket connections drifted %d apart between the workers: %r" % (widest, held))


main(test)
