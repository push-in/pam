"""Rooms and broadcasts across the connections of a worker."""
import os
import sys

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403


def connect(host, port):
    c = Client(host, port)
    return c, c.expect_event("welcome")["id"]


def sync(c):
    """Round trip so every earlier message of this client was handled."""
    c.send_event("echo", "sync")
    check(c.expect_event("echo") == "sync", "sync")


def test(host, port):
    a, a_id = connect(host, port)
    b, b_id = connect(host, port)
    c, c_id = connect(host, port)
    a.send_event("join", "r1")
    b.send_event("join", "r1")
    sync(a)
    sync(b)
    c.send_event("room", {"room": "r1", "message": "hi"})
    check(a.expect_event("room") == "hi", "a in r1")
    check(b.expect_event("room") == "hi", "b in r1")
    sync(c)  # c is not in r1: its next message is the echo

    c.send_event("all", {"from": c_id})
    for client in (a, b, c):
        check(client.expect_event("all") == {"from": c_id}, "broadcast")

    a.send_event("leave", "r1")
    sync(a)
    c.send_event("room", {"room": "r1", "message": "only b"})
    check(b.expect_event("room") == "only b", "b still in r1")
    sync(a)

    b.send_event("join", "watchers")
    sync(b)
    a.close()
    a.expect_close()
    check(b.expect_event("left") == a_id, "disconnect handlers can reach rooms")
    c.send_event("all", "after")
    check(b.expect_event("all") == "after" and c.expect_event("all") == "after", "broadcast after a disconnect")


main(test)
