"""A WebSocket adapter that is down does not fail emits (one worker).

While publish() throws (Redis or NATS unreachable), the sockets of the worker
still get every emit, from an HTTP request and from a WebSocket handler, and
neither fails: the runtime logs the failure once and stops publishing for a
pause (1 s, growing to 30 s), as it pauses poll(). When the adapter is back,
one line reports how many events reached only this worker meanwhile. An
error of the caller (the adapter's LogicException for a channel it refuses)
fails the emit that sent it before any socket gets the event, and pauses
nothing.
"""
import json
import os
import sys
import time

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403

FLAG = "adapter-down"


def log_lines(text):
    with open("server.log", encoding="utf-8", errors="replace") as handle:
        return [line.rstrip("\n") for line in handle if text in line]


def emit(host, port, room, text, expected=200):
    status, body = http_post(host, port, "/emit?room=%s&text=%s" % (room, text))
    check(status == expected, "POST /emit room=%s text=%s: %d %r" % (room, text, status, body))


def test(host, port):
    c = Client(host, port)
    c.expect_event("welcome")
    for room in ("r", "refused"):
        c.send_event("join", room)
        check(c.expect_event("joined") == room, "joined %s" % room)

    # Adapter up. A channel the adapter refuses fails that emit (500) only, and
    # the socket in that room does not get it: the next event is "up".
    emit(host, port, "refused", "x", expected=500)
    # An empty event name is refused before it is published.
    status, body = http_post(host, port, "/emit-empty?room=r&text=e")
    check(status == 200 and json.loads(body)["refused"] is True, "empty event: %d %r" % (status, body))
    emit(host, port, "r", "up")
    check(c.expect_event("from-http", timeout=2)["text"] == "up", "event with the adapter up (not the refused one)")
    with open("published.jsonl", encoding="utf-8") as handle:
        published = [json.loads(line) for line in handle]
    check([json.loads(payload)["event"] for _, payload in published] == ["from-http", "from-http"],
          "published while up (the refused x, then up; never the empty event): %r" % published)

    # Adapter down: the first publish fails and pauses publishing; the second
    # emit and the WebSocket handler's emit are not published at all.
    open(FLAG, "w").close()
    emit(host, port, "r", "down1")
    check(c.expect_event("from-http", timeout=2)["text"] == "down1", "HTTP emit with the adapter down")
    emit(host, port, "r", "down2")
    check(c.expect_event("from-http", timeout=2)["text"] == "down2", "HTTP emit while publishing pauses")
    c.send_event("say", "down3")
    check(c.expect_event("said", timeout=2) == "down3", "WebSocket handler emit with the adapter down")

    # Adapter back after the 1 s pause: the next emit publishes again.
    os.remove(FLAG)
    time.sleep(1.3)
    emit(host, port, "r", "back")
    check(c.expect_event("from-http", timeout=2)["text"] == "back", "event with the adapter back")

    failed = log_lines("WebSocket adapter publish failed")
    check(len(failed) == 1, "one failure line while paused, got %r" % failed)
    check("Adapter unreachable (publish)." in failed[0] and '"pauseSeconds":1' in failed[0], failed[0])
    check(not any("refuses" in line for line in failed), "the caller's error paused publishing: %r" % failed)
    recovered = log_lines("WebSocket adapter publish recovered")
    check(len(recovered) == 1 and '"localOnly":3' in recovered[0], "recovery line %r" % recovered)


main(test)
