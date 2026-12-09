"""Workers drain the WebSocket adapter on their own (two workers, file adapter).

An HTTP emit reaches the sockets of the worker that served it at once, and
those of the other worker through the adapter: within websocketAdapterPollMs
(100 ms by default), not at that worker's next event or heartbeat (60 s here).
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


main(test)
