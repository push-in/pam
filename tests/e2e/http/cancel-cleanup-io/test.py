"""A client that leaves does not leave its request behind, even when cleanup waits.

The runtime throws its cancellation (Pam\\Http\\RequestCancelled) into the
suspended request Fiber. When the unwinding code waited again (I/O in a finally,
a catch or a destructor), nothing resumed it: the request stayed in the dispatch
table for the worker's life, with its Fiber and the socket its cleanup held.
Now every such wait is cancelled too, so the Fiber ends, its socket closes and
the table is back to the one request asking. Code that catches every
cancellation and waits again is dropped after a bounded number of them.
"""
import json
import os
import socket
import sys
import threading
import time

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403

ABORTED = 20
CANCEL_ATTEMPTS = 64


def holder():
    """A listener that accepts and never answers: the cleanup's socket waits on it."""
    listener = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    listener.bind(("127.0.0.1", 0))
    listener.listen(64)
    held = []

    def accept():
        while True:
            try:
                connection, _ = listener.accept()
            except OSError:
                return
            held.append(connection)

    threading.Thread(target=accept, daemon=True).start()
    return listener.getsockname()[1]


def abort(host, port, path, count):
    """Sends count requests, waits until PHP runs all of them, then closes every connection."""
    route = path.split("?", 1)[0]
    expected = pending(host, port)["started"][route] + count
    clients = []
    for _ in range(count):
        sock = socket.create_connection((host, port), timeout=10)
        sock.sendall(("GET %s HTTP/1.1\r\nHost: %s:%d\r\nConnection: close\r\n\r\n" % (path, host, port)).encode())
        clients.append(sock)
    settle(host, port, lambda s: s["started"][route] >= expected, "PHP started %d %s requests" % (count, route))
    for sock in clients:
        sock.close()


def pending(host, port):
    sock, status, headers, rest = http_request(host, port, "/pending", [("Connection", "close")])
    try:
        body = read_body(sock, headers, rest)
    finally:
        sock.close()
    check(status == 200, "GET /pending: %d %r" % (status, body))
    return json.loads(body)


def settle(host, port, done, message):
    deadline = time.monotonic() + 3
    while True:
        state = pending(host, port)
        if done(state):
            return state
        check(time.monotonic() < deadline, "%s: %r" % (message, state))
        time.sleep(0.05)


def test(host, port):
    base = pending(host, port)
    check(base["httpDispatches"] == 1, "only GET /pending is pending at the start: %r" % base)

    # Control: an aborted request with nothing to clean up was already dropped.
    abort(host, port, "/plain", 5)
    settle(host, port, lambda s: s["httpDispatches"] == 1 and s["openFds"] <= base["openFds"],
           "5 aborted requests without cleanup leave nothing pending")

    hold = holder()
    abort(host, port, "/slow?hold=%d" % hold, ABORTED)
    settle(host, port,
           lambda s: s["cleanups"] >= ABORTED and s["httpDispatches"] == 1 and s["openFds"] <= base["openFds"],
           "%d aborted requests ran their cleanup, none stays pending and their sockets closed" % ABORTED)

    abort(host, port, "/stubborn", 2)
    state = settle(host, port,
                   lambda s: s["httpDispatches"] == 1 and s["swallowed"] >= 2 * CANCEL_ATTEMPTS,
                   "requests that swallow every cancellation are dropped after %d" % CANCEL_ATTEMPTS)
    check(state["swallowed"] == 2 * CANCEL_ATTEMPTS, "each one saw exactly %d cancellations: %r" % (CANCEL_ATTEMPTS, state))


main(test)
