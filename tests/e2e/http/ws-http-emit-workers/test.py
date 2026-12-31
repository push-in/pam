"""HTTP handlers reach the WebSocket sockets of their own worker (two workers).

Each worker keeps its sockets and rooms. An emit made in an HTTP request
reaches the sockets of the worker that served it; without an adapter (Redis
Streams, NATS) the sockets of the other worker get nothing.

The test does not depend on how the kernel spreads new connections: Linux
hashes them over the workers' SO_REUSEPORT sockets, while on macOS the
workers race on one shared listener and one of them can win every accept.
It keeps one keep-alive HTTP connection per worker and sends each emit on the
connection of the worker it wants. Each new connection opens while the
workers it does not target are blocked in a request (/hold), so on a shared
listener only a free worker can accept it; on Linux a miss is retried.
"""
import http.client
import json
import os
import sys
import time

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403

WORKERS = 2
SOCKETS_PER_WORKER = 2
# On Linux each new connection reaches the free worker with a chance of one in
# two (the SO_REUSEPORT hash; `pam server.php` does not balance its workers).
# Two hits in 16 attempts missed about once in 2,000 runs; in 64 the miss is
# below one in 10^16. Attempts stop as soon as a worker has its sockets.
ATTEMPTS = 64
HOLD_MS = 400


def call(connection, method, path):
    """A request on a kept-alive connection; returns the JSON answer."""
    connection.request(method, path, body=b"" if method == "POST" else None)
    response = connection.getresponse()
    body = response.read()
    check(response.status == 200, "%s %s: %d %r" % (method, path, response.status, body))
    return json.loads(body)


class Held:
    """Blocks the workers behind `connections` while a new connection opens."""

    def __init__(self, connections):
        self.connections = list(connections)

    def __enter__(self):
        for connection in self.connections:
            connection.request("GET", "/hold?ms=%d" % HOLD_MS)
        time.sleep(0.1)  # each held worker is inside usleep() before the next connect

    def __exit__(self, kind, value, trace):
        for connection in self.connections:
            response = connection.getresponse()
            body = response.read()
            if kind is None:
                check(response.status == 200, "GET /hold: %d %r" % (response.status, body))
        return False


def sync(c):
    """The next event is the echo: nothing else was sent to this socket before it."""
    c.send_event("echo", "sync")
    message = c.recv_event(timeout=5)
    check(message == {"event": "echo", "data": "sync"}, "expected only the echo, got %r" % message)


def test(host, port):
    workers = {}  # pid -> kept-alive HTTP connection served by that worker
    for _ in range(ATTEMPTS):
        if len(workers) == WORKERS:
            break
        with Held(workers.values()):
            connection = http.client.HTTPConnection(host, port, timeout=10)
            pid = call(connection, "GET", "/pid")["pid"]
        if pid in workers:
            connection.close()
        else:
            workers[pid] = connection
    check(len(workers) == WORKERS, "HTTP connections reach %d workers: %r" % (WORKERS, sorted(workers)))

    sockets = []  # (client, pid)
    for target in sorted(workers):
        others = [connection for pid, connection in workers.items() if pid != target]
        for _ in range(ATTEMPTS):
            if sum(1 for _, owner in sockets if owner == target) >= SOCKETS_PER_WORKER:
                break
            with Held(others):
                c = Client(host, port)
                welcome = c.expect_event("welcome")
            check(welcome["pid"] in workers, "welcome from an unknown worker: %r" % welcome)
            c.send_event("join", "r")
            check(c.expect_event("joined") == "r", "joined")
            sockets.append((c, welcome["pid"]))
    for pid in workers:
        held = sum(1 for _, owner in sockets if owner == pid)
        check(held >= SOCKETS_PER_WORKER, "worker %d holds %d sockets: %r" % (pid, held, [owner for _, owner in sockets]))

    for attempt in range(3 * WORKERS):
        pid = sorted(workers)[attempt % WORKERS]
        answer = call(workers[pid], "POST", "/emit?room=r&text=n%d" % attempt)
        check(answer == {"pid": pid}, "POST /emit stays on the worker of its connection: %r" % answer)
        for client, owner in sockets:
            if owner == pid:
                event = client.expect_event("from-http", timeout=1)
                check(event == {"text": "n%d" % attempt, "pid": pid}, "the serving worker's sockets: %r" % event)
            else:
                sync(client)  # the other worker's sockets: no adapter, no event
    for connection in workers.values():
        connection.close()


main(test)
