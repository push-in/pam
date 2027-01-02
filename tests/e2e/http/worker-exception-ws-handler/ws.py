"""A WebSocket handler throws with --recycle-worker-on-exception, then the
worker gets no traffic at all. The retired worker must exit on its own and
the replacement must answer.

A: an event handler throws, the client hangs up.
B: a disconnect handler throws (the worker has no connection left).
"""
import os
import sys
import time

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403


def alive(pid):
    try:
        with open("/proc/%d/stat" % pid) as f:
            return f.read().rsplit(")", 1)[1].split()[0] != "Z"
    except OSError:
        return False


def wait_gone(pid, what):
    deadline = time.time() + 15
    while alive(pid):
        check(time.time() < deadline, "%s: retired worker %d still alive after 15 s without traffic" % (what, pid))
        time.sleep(0.1)


def fresh_client(host, port, old):
    deadline = time.time() + 10
    while True:
        try:
            c = Client(host, port)
            pid = c.expect_event("welcome")["pid"]
            if pid != old:
                return c, pid
            c.shutdown()
        except (Closed, Failure, OSError, ValueError):
            pass
        check(time.time() < deadline, "worker %d was not replaced" % old)
        time.sleep(0.1)


def test(host, port):
    # A: event handler throws
    c = Client(host, port)
    pid_a = c.expect_event("welcome")["pid"]
    time.sleep(0.5)  # let the tick park first if it would
    c.send_event("boom")
    try:
        while True:
            opcode, payload = c.recv_message(timeout=5)
            if opcode == CLOSE:
                break
    except (Closed, Failure, OSError):
        pass
    c.shutdown()
    wait_gone(pid_a, "event handler")

    # B: disconnect handler throws
    c, pid_b = fresh_client(host, port, pid_a)
    c.send_event("arm")
    check(c.expect_event("armed")["pid"] == pid_b, "armed by another worker")
    time.sleep(0.5)
    c.close()
    c.shutdown()
    wait_gone(pid_b, "disconnect handler")

    c, pid_c = fresh_client(host, port, pid_b)
    c.send_event("q")
    check(c.expect_event("answer") == {"pid": pid_c}, "answer of the replacement")
    c.close()


main(test)
