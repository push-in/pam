"""HTTP handlers reach the WebSocket sockets of their own worker (two workers).

Each worker keeps its sockets and rooms. An emit made in an HTTP request
reaches the sockets of the worker that served it; without an adapter (Redis
Streams, NATS) the sockets of the other worker get nothing.
"""
import json
import os
import sys

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403


def sync(c):
    """The next event is the echo: nothing else was sent to this socket before it."""
    c.send_event("echo", "sync")
    message = c.recv_event(timeout=5)
    check(message == {"event": "echo", "data": "sync"}, "expected only the echo, got %r" % message)


def test(host, port):
    sockets = []  # (client, pid)
    for _ in range(16):
        c = Client(host, port)
        welcome = c.expect_event("welcome")
        c.send_event("join", "r")
        check(c.expect_event("joined") == "r", "joined")
        sockets.append((c, welcome["pid"]))
        pids = {pid for _, pid in sockets}
        if len(pids) == 2 and len(sockets) >= 4:
            break
    served = set()
    for attempt in range(40):
        status, body = http_post(host, port, "/emit?room=r&text=n%d" % attempt)
        check(status == 200, "POST /emit: %d %r" % (status, body))
        pid = json.loads(body)["pid"]
        served.add(pid)
        for client, owner in sockets:
            if owner == pid:
                event = client.expect_event("from-http", timeout=1)
                check(event == {"text": "n%d" % attempt, "pid": pid}, "the serving worker's sockets: %r" % event)
            else:
                sync(client)  # the other worker's sockets: no adapter, no event
        if served >= {owner for _, owner in sockets}:
            break
    check(served >= {owner for _, owner in sockets}, "requests reached every worker that holds a socket")


main(test)
