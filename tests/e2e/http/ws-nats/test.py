"""Two workers share WebSocket events through NATS (board #1011).

Pam\\WS\\NatsAdapter used to keep the connection it opened at boot, which
turned off the post-boot zygote (`pam start` fell back to pre-boot forking).
It now closes that connection before the fork, and each worker subscribes on
its own connection right after it: the zygote stays on, NATS sees one
subscribed connection per worker, and an emit on either worker reaches the
sockets of both, from the first one on. After a NATS restart the workers
subscribe again and every socket gets the events.
"""
import json
import os
import signal
import subprocess
import sys
import time

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403


def emit_everywhere(host, port, sockets, text):
    status, body = http_post(host, port, "/emit?room=r&text=" + text)
    check(status == 200, "POST /emit: %d %r" % (status, body))
    pid = json.loads(body)["pid"]
    for client, owner in sockets:
        event = client.expect_event("from-http", timeout=3)
        check(event == {"text": text, "pid": pid}, "event %r on a socket of %s" % (event, owner))
    return pid


def log(text):
    with open("server.log", encoding="utf-8", errors="replace") as handle:
        return [line for line in handle if text in line]


def subscribed():
    try:
        with open("nats.json") as handle:
            return json.load(handle)["subscribed"]
    except (OSError, ValueError):
        return None


def test(host, port):
    deadline = time.monotonic() + 10
    while not log("started 2 worker(s)"):
        check(time.monotonic() < deadline, "the master never started 2 workers")
        time.sleep(0.05)
    check(log("post-boot zygote ready"), "post-boot zygote disabled: %r" % log("zygote"))
    sockets = []  # (client, pid), two per worker
    seen = []
    for _ in range(64):
        c = Client(host, port)
        welcome = c.expect_event("welcome")
        seen.append(welcome["pid"])
        if sum(1 for _, pid in sockets if pid == welcome["pid"]) >= 2:
            c.close()
            continue
        c.send_event("join", "r")
        check(c.expect_event("joined") == "r", "joined")
        sockets.append((c, welcome["pid"]))
        if len(sockets) == 4:
            break
    check(len({pid for _, pid in sockets}) == 2, "sockets on both workers: %r" % seen)
    # One subscription per worker; the boot connection of the zygote is gone
    # and no worker shares a connection it inherited.
    check(subscribed() == 2, "subscribed NATS connections: %r" % subscribed())

    # No warm-up: the first emits already reach both workers' sockets.
    served = {emit_everywhere(host, port, sockets, "n%d" % attempt) for attempt in range(20)}
    check(len(served) == 2, "both workers served emits: %r" % served)

    # NATS restarts on the same port: after the poll pause (1 s at first) the
    # workers subscribe again, and once the publish pause is over every
    # socket gets the events.
    nats_port = open("nats.port").read()
    os.kill(int(open("nats.pid").read()), signal.SIGTERM)
    os.unlink("nats.json")  # the new stub writes its own
    time.sleep(0.3)
    status, body = http_post(host, port, "/emit?room=r&text=down")
    check(status == 200, "POST /emit with NATS down: %d %r" % (status, body))
    pid = json.loads(body)["pid"]
    for client, owner in sockets:
        if owner == pid:
            check(client.expect_event("from-http", timeout=3)["text"] == "down", "local event with NATS down")
    subprocess.Popen(["python3", "-I", "-B", "nats_stub.py", os.getcwd(), nats_port],
                     stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    deadline = time.monotonic() + 10
    while subscribed() != 2:
        check(time.monotonic() < deadline, "workers did not subscribe again: %r" % subscribed())
        time.sleep(0.1)
    # The emit that failed while NATS was down paused publishing for 1 s
    # (local-only meanwhile), and that pause started before the restart.
    time.sleep(1.5)
    for attempt in range(6):
        emit_everywhere(host, port, sockets, "back%d" % attempt)
    check(not log("could not subscribe after fork"), "a worker could not subscribe after its fork")
    check(not log("reach only the sockets"), "warned about sockets without an adapter")


main(test)
