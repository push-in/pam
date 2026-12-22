"""Two workers share WebSocket events through Redis Streams (board #991).

Pam\\WS\\RedisStreamsAdapter runs without the phpredis extension, through the
runtime's RESP client: an HTTP emit on either worker reaches the sockets of
both, 20 of 20. With Redis gone the worker that served the emit still
delivers to its own sockets and logs the failure with Redis's address; once
Redis is back the workers reconnect and every socket gets the events again.
The server never warned about sockets without an adapter, and the
connection the adapter opens at boot does not turn off the post-boot zygote.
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


def test(host, port):
    # Both workers accept before the first socket: on a busy machine the
    # second one can still be forking when the port answers.
    deadline = time.monotonic() + 10
    while not log("started 2 worker(s)"):
        check(time.monotonic() < deadline, "the master never started 2 workers")
        time.sleep(0.05)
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

    served = {emit_everywhere(host, port, sockets, "n%d" % attempt) for attempt in range(20)}
    check(len(served) == 2, "both workers served emits: %r" % served)

    # Redis goes away: emits still reach the sockets of the worker that ran them.
    redis_port = open("redis.port").read()
    os.kill(int(open("redis.pid").read()), signal.SIGTERM)
    time.sleep(0.3)
    status, body = http_post(host, port, "/emit?room=r&text=down")
    check(status == 200, "POST /emit with Redis down: %d %r" % (status, body))
    pid = json.loads(body)["pid"]
    for client, owner in sockets:
        if owner == pid:
            check(client.expect_event("from-http", timeout=3)["text"] == "down", "local event with Redis down")
    deadline = time.monotonic() + 5
    while not log("Redis operation failed after reconnect attempts (tcp://127.0.0.1:%s)" % redis_port):
        check(time.monotonic() < deadline, "no log line names Redis's address")
        time.sleep(0.1)

    # Redis is back on the same port: after the pause (1 s at first) every
    # socket gets the events again. Sockets of the other worker never got
    # "down": the first event they see is a later one.
    subprocess.Popen(["python3", "-I", "-B", "redis_stub.py", os.getcwd(), redis_port],
                     stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    time.sleep(2.5)
    for attempt in range(6):
        emit_everywhere(host, port, sockets, "back%d" % attempt)
    check(log("WebSocket adapter publish recovered") or log("WebSocket adapter poll failed"),
          "the outage was logged")
    check(not log("reach only the sockets"), "warned about sockets without an adapter")
    # The adapter proves Redis at boot and closes that connection: the
    # post-boot zygote stays on.
    check(log("post-boot zygote ready"), "post-boot zygote disabled: %r" % log("zygote"))


main(test)
