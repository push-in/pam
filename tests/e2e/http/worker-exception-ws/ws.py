"""A WebSocket event right after an unhandled exception retired the worker.

The worker must not run PHP for it: the event would read the rest of the
reply the exception left half read. Its socket is closed (1012 service
restart, or 1001 once the drain got there first) and a new connection to the
replacement answers cleanly.
"""
import os
import sys
import time

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403


def get(host, port, path):
    sock, status, headers, rest = http_request(host, port, path, [])
    body = read_body(sock, headers, rest)
    sock.close()
    return status, body.decode()


def test(host, port):
    c = Client(host, port)
    pid = c.expect_event("welcome")["pid"]
    c.send_event("q")
    check(c.expect_event("answer") == {"pid": pid, "reply": "w-part1 w-part2"}, "answer before the exception")

    status, body = get(host, port, "/e")
    check(status == 500, "/e answered %d: %s" % (status, body))
    c.send_event("q")
    while True:
        try:
            opcode, payload = c.recv_message()
        except Closed:
            break  # the drain may close the TCP connection first
        if opcode == CLOSE:
            check(payload.close_code() in (1012, 1001), "close %r" % payload)
            break
        check(b"part" not in payload, "an event of the retired worker ran PHP: %r" % payload)

    deadline = time.time() + 10
    while True:
        try:
            fresh = Client(host, port)
            welcome = fresh.expect_event("welcome")
            if welcome["pid"] != pid:
                break
            fresh.shutdown()
        except (Closed, Failure, OSError, ValueError):
            pass
        check(time.time() < deadline, "worker %d was not replaced" % pid)
        time.sleep(0.1)
    fresh.send_event("q")
    check(fresh.expect_event("answer") == {"pid": welcome["pid"], "reply": "w-part1 w-part2"}, "answer of the replacement")


main(test)
