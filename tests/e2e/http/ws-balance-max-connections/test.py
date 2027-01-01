"""Balancing between workers never hands a worker more connections than its
maxConnections (`pam start --workers 2`, maxConnections 8).

WebSocket connections weigh in the balancing but not in maxConnections. When
the clients of one worker leave, that worker holds nothing next to a sibling
with many WebSocket connections, so the sibling hands it the new
connections: it may take up to its limit, and the rest waits in the kernel
queues. 30 connections are opened first and sent their request only then (an
idle keep-alive connection past a response would be closed to make room):
each worker answers 8 of them at most.
"""
import os
import select
import socket
import sys
import time

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403

LIMIT = 8
SOCKETS = 40
HTTP = 30
WAIT_S = 3.0


def test(host, port):
    by_worker = {}
    for _ in range(SOCKETS):
        c = Client(host, port)
        by_worker.setdefault(c.expect_event("welcome")["pid"], []).append(c)
    check(len(by_worker) == 2, "sockets on %d workers" % len(by_worker))
    emptied, busy = sorted(by_worker, key=lambda pid: len(by_worker[pid]))
    check(len(by_worker[busy]) >= 10, "WebSocket connections per worker: %r" % {p: len(c) for p, c in by_worker.items()})
    for c in by_worker[emptied]:
        c.shutdown()
    time.sleep(0.5)  # the emptied worker notices the closes and publishes its count

    opened = [socket.create_connection((host, port), timeout=5) for _ in range(HTTP)]
    time.sleep(0.5)  # accepted (or queued) before any request
    pending = {}
    for s in opened:
        s.sendall(b"GET /pid HTTP/1.1\r\nHost: x\r\n\r\n")
        s.setblocking(False)
        pending[s] = b""
    served = {}
    deadline = time.monotonic() + WAIT_S
    while pending and time.monotonic() < deadline:
        ready, _, _ = select.select(list(pending), [], [], 0.1)
        for s in ready:
            chunk = s.recv(4096)
            check(chunk != b"", "connection closed before its response")
            pending[s] += chunk
            head, _, body = pending[s].partition(b"\r\n\r\n")
            if b"}" in body:
                pid = int(body.split(b'"pid":')[1].split(b"}")[0])
                served[pid] = served.get(pid, 0) + 1
                del pending[s]
    check(served, "no HTTP connection answered within %.0f s" % WAIT_S)
    check(max(served.values()) <= LIMIT,
          "a worker served %r HTTP connections with maxConnections %d (emptied %d, busy %d)"
          % (served, LIMIT, emptied, busy))
    check(sum(served.values()) >= LIMIT + 1,
          "only %d HTTP connections answered: %r" % (sum(served.values()), served))


main(test)
