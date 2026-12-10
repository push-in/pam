"""A client's invalid WebSocket messages: warnings with a bounded size, and a close with 1008.

Protocol errors (not JSON, not an object, no event, no handler for the event,
a bad acknowledgement id, binary with no handler) get the error event and one
warning line each; the 11th within 60 s closes the socket with 1008 and logs
one more line, and nothing after it is logged. An exception thrown by the
application's handler stays an error line, and does not close the socket.
"""
import json
import os
import sys
import time

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403

FAILED = {"message": "The WebSocket event failed."}


def fresh(host, port):
    c = Client(host, port)
    return c, c.expect_event("welcome")["id"]


def log_lines(socket_id, settle=0.5):
    """The JSON log lines about one socket, read once they stop growing."""
    previous = None
    deadline = time.time() + 10
    while time.time() < deadline:
        with open("server.log", "rb") as handle:
            raw = handle.read()
        if raw == previous:
            break
        previous = raw
        time.sleep(settle)
    lines = []
    for line in raw.splitlines():
        if socket_id.encode() not in line:
            continue
        check(len(line) < 1024, "a log line of %d bytes: %r" % (len(line), line[:200]))
        lines.append(json.loads(line))
    return lines


def test(host, port):
    # each kind of invalid message: the error event, one warning, the socket stays open
    c, socket_id = fresh(host, port)
    invalid = [
        lambda: c.send_text("not json"),
        lambda: c.send_text("42"),
        lambda: c.send_text('{"data":1}'),
        lambda: c.send_text('{"event":"nope"}'),
        lambda: c.send_text('{"event":"echo","id":{"a":1}}'),
        lambda: c.send_binary(b"\x00\x01"),
    ]
    for send in invalid:
        send()
        check(c.expect_event("error") == FAILED, "error event")
    c.send_event("echo", 1)
    check(c.expect_event("echo") == 1, "open after %d protocol errors" % len(invalid))
    lines = log_lines(socket_id)
    check([line["level"] for line in lines] == ["warning"] * len(invalid), "levels %r" % lines)
    check(all(line["message"] == "Invalid WebSocket message" for line in lines), "messages %r" % lines)
    check(lines[3]["context"]["message"] == "No handler registered for event nope.", "%r" % lines[3])

    # a 900 KB event name: one line under 1 KB (log_lines checks the size)
    c, socket_id = fresh(host, port)
    c.send_text(json.dumps({"event": "é" * 450000}, ensure_ascii=False))
    check(c.expect_event("error") == FAILED, "error event for a long name")
    lines = log_lines(socket_id)
    check(len(lines) == 1, "lines %r" % lines)
    name = lines[0]["context"]["message"]
    check(name == "No handler registered for event " + "é" * 64 + "....", "cut name %r" % name)

    # 5,000 invalid messages: 10 error events, then 1008; at most 11 lines
    c, socket_id = fresh(host, port)
    sent = 0
    try:
        for _ in range(5000):
            c.send_event("nope")
            sent += 1
    except OSError:
        pass
    for n in range(10):
        check(c.expect_event("error") == FAILED, "error event %d" % n)
    frame = c.expect_close(1008, reason="too many invalid messages")
    check(frame is not None, "close frame")
    c.shutdown()
    lines = log_lines(socket_id)
    check(len(lines) == 11, "%d lines after %d invalid messages: %r" % (len(lines), sent, lines[-2:]))
    check(all(line["level"] == "warning" for line in lines), "levels %r" % lines)
    check(lines[-1]["message"] == "WebSocket closed after too many invalid messages", "last %r" % lines[-1])

    # the application's own exception: an error line per message, and the socket stays open
    c, socket_id = fresh(host, port)
    for _ in range(20):
        c.send_event("boom")
        check(c.expect_event("error") == FAILED, "error event for a handler failure")
    c.send_event("echo", 2)
    check(c.expect_event("echo") == 2, "open after 20 handler failures")
    lines = log_lines(socket_id)
    check(len(lines) == 20 and all(line["level"] == "error" for line in lines), "handler lines %r" % lines[:2])
    check(lines[0]["context"]["message"] == "handler failed", "%r" % lines[0])


main(test)
