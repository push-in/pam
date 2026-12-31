"""HTTP handlers reach the WebSocket sockets of their worker (one worker).

An emit made while PHP serves an HTTP request (a room, a room except some
sockets, one socket, every socket, a close) is applied once that PHP call
returns, also after the request awaited. Data JSON cannot encode fails that emit alone, over HTTP and in a
WebSocket handler, and socket ids cannot be guessed.
"""
import json
import os
import re
import sys

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403


def connect(host, port):
    c = Client(host, port)
    welcome = c.expect_event("welcome")
    check(re.fullmatch(r"socket-[0-9a-f]{32}", welcome["id"]) is not None, "unguessable id %r" % welcome["id"])
    return c, welcome


def join(c, room):
    c.send_event("join", room)
    check(c.expect_event("joined") == room, "joined %s" % room)


def sync(c):
    """The next event is the echo: nothing else was sent to this socket before it."""
    c.send_event("echo", "sync")
    message = c.recv_event(timeout=5)
    check(message == {"event": "echo", "data": "sync"}, "expected only the echo, got %r" % message)


def post(host, port, path):
    status, body = http_post(host, port, path)
    check(status == 200, "POST %s: %d %r" % (path, status, body))
    return json.loads(body)


def test(host, port):
    a, a_welcome = connect(host, port)
    b, b_welcome = connect(host, port)
    c, c_welcome = connect(host, port)
    check(len({a_welcome["id"], b_welcome["id"], c_welcome["id"]}) == 3, "distinct ids")
    join(a, "r")
    join(b, "r")

    answer = post(host, port, "/emit?room=r&text=one")
    for client in (a, b):
        check(client.expect_event("from-http", timeout=1) == {"text": "one", "pid": answer["pid"]}, "room emit")
    sync(c)  # not in r

    # except(): the named sockets are left out, the rest of the room gets it,
    # and the emitter it was called on still reaches everyone.
    post(host, port, "/emit-except?room=r&text=others&except=%s" % a_welcome["id"])
    check(b.expect_event("from-http", timeout=1)["text"] == "others", "a socket that is not excepted")
    for client in (a, b):
        message = client.recv_event(timeout=1)
        check(message["event"] == "all" and message["data"]["text"] == "others", "next event is `all`: %r" % message)
        sync(client)
    post(host, port, "/emit-except?room=r&text=nobody&except=%s,%s" % (a_welcome["id"], b_welcome["id"]))
    for client in (a, b):
        message = client.recv_event(timeout=1)
        check(message["event"] == "all" and message["data"]["text"] == "nobody", "both excepted: %r" % message)
    a.send_event("say-others", "hi")
    check(b.expect_event("said", timeout=1) == "hi", "a WebSocket handler emits to the others")
    sync(a)  # the sender did not get its own event
    sync(c)

    post(host, port, "/emit-after-await?room=r&text=two")
    for client in (a, b):
        check(client.expect_event("from-http", timeout=1)["text"] == "two", "emit after an await")
    sync(c)

    post(host, port, "/broadcast?text=three")
    for client in (a, b, c):
        check(client.expect_event("everyone", timeout=1)["text"] == "three", "broadcast")

    post(host, port, "/socket?id=%s&text=four" % c_welcome["id"])
    check(c.expect_event("direct", timeout=1) == "four", "one socket")
    sync(a)
    sync(b)

    post(host, port, "/emit-bad?room=r&text=five")
    for client in (a, b):
        check(client.expect_event("from-http", timeout=1)["text"] == "five", "the encodable emit of the request")
        sync(client)

    a.send_event("bad")
    check(a.expect_event("fine") == "before", "emits before the failing one are sent")
    error = a.expect_event("error")
    check(isinstance(error, dict) and "message" in error, "the event reports its error: %r" % error)
    for client in (a, b, c):
        sync(client)  # the worker and every socket are still up

    post(host, port, "/kick?id=%s" % b_welcome["id"])
    b.expect_close(1000)
    post(host, port, "/emit?room=r&text=six")
    check(a.expect_event("from-http", timeout=1)["text"] == "six", "room after a close")


main(test)
