"""Workers drain the WebSocket adapter on their own (two workers, file adapter).

An HTTP emit reaches the sockets of the worker that served it at once, and
those of the other worker through the adapter: within websocketAdapterPollMs
(100 ms by default), not at that worker's next event or heartbeat (60 s here).
A room emit with except() leaves the named sockets out on both workers.
"""
import json
import os
import sys
import time

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403


def test(host, port):
    sockets = []  # (client, pid)
    for _ in range(16):
        c = Client(host, port)
        welcome = c.expect_event("welcome")
        c.welcome = welcome
        c.send_event("join", "r")
        check(c.expect_event("joined") == "r", "joined")
        sockets.append((c, welcome["pid"]))
        if len({pid for _, pid in sockets}) == 2 and len(sockets) >= 4:
            break
    check(len({pid for _, pid in sockets}) == 2, "sockets on both workers: %r" % [pid for _, pid in sockets])
    served = set()
    slowest = 0.0
    for attempt in range(20):
        sent = time.monotonic()
        status, body = http_post(host, port, "/emit?room=r&text=n%d" % attempt)
        check(status == 200, "POST /emit: %d %r" % (status, body))
        pid = json.loads(body)["pid"]
        served.add(pid)
        for client, owner in sockets:
            event = client.expect_event("from-http", timeout=2)
            check(event == {"text": "n%d" % attempt, "pid": pid}, "event %r on a socket of %s" % (event, owner))
            if owner != pid:
                slowest = max(slowest, time.monotonic() - sent)
    check(slowest < 1.0, "the other worker's sockets waited %.3f s" % slowest)

    # except() holds on both workers: one excepted socket per worker, so the
    # serving worker leaves out its own and the adapter carries the other.
    ids = [client.welcome["id"] for client, _ in sockets]
    excepted = {}
    for (client, owner), socket_id in zip(sockets, ids):
        excepted.setdefault(owner, socket_id)
    for attempt in range(4):
        status, body = http_post(host, port, "/emit-except?room=r&text=x%d&except=%s" % (attempt, ",".join(excepted.values())))
        check(status == 200, "POST /emit-except: %d %r" % (status, body))
        pid = json.loads(body)["pid"]
        for (client, owner), socket_id in zip(sockets, ids):
            if socket_id not in excepted.values():
                event = client.expect_event("from-http", timeout=2)
                check(event == {"text": "x%d" % attempt, "pid": pid}, "event %r on a socket of %s" % (event, owner))
            message = client.recv_event(timeout=2)
            check(
                message == {"event": "all", "data": {"text": "x%d" % attempt, "pid": pid}},
                "next event on %s socket of %s (served by %s): %r"
                % ("an excepted" if socket_id in excepted.values() else "a", owner, pid, message),
            )


main(test)
