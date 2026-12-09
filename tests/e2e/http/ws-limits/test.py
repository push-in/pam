"""Limits: websocketMaxMessageBytes (1009), websocketQueueCapacity, websocketMaxConnections, websocketCompression off."""
import os
import sys

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403
import time  # noqa: E402

MAX = 4096


def event_of_size(size):
    prefix, suffix = b'{"event":"echo","data":"', b'"}'
    return prefix + b"x" * (size - len(prefix) - len(suffix)) + suffix


def close_all(clients):
    for c in clients:
        c.close()
        c.expect_close()
        c.shutdown()


def open_with_retry(host, port):
    deadline = time.time() + 5
    while True:
        try:
            return Client(host, port)
        except Failure:
            if time.time() > deadline:
                raise
            time.sleep(0.05)


def test(host, port):
    c = Client(host, port, extensions="permessage-deflate")
    check(not c.deflate, "websocketCompression=false must not negotiate permessage-deflate")
    c.expect_event("welcome")
    c.send_frame(TEXT, event_of_size(MAX - 1))
    check(len(c.expect_event("echo")) == MAX - 1 - 26, "a message below the limit is accepted")
    # fragments may add up beyond one frame, below twice the limit
    payload = event_of_size(MAX + 1000)
    c.send_frame(TEXT, payload[:3000], fin=False)
    c.send_frame(CONT, payload[3000:])
    c.expect_event("echo")

    # the server never limits what it sends
    c.send_event("size", MAX * 4)
    check(len(c.expect_event("size")) == MAX * 4, "server message above the inbound limit")

    # websocketQueueCapacity: a burst beyond the queue is dropped
    c.send_event("flood", 20)
    received = []
    try:
        while True:
            received.append(c.expect_event("flood", timeout=1))
    except (OSError, Closed):
        pass
    if REFERENCE:
        check(1 <= len(received) < 20, "flood received %d" % len(received))
    else:
        check(received == [0, 1, 2, 3], "flood received %r" % received)
    c.send_event("echo", "after")
    check(c.expect_event("echo") == "after", "the connection survives backpressure")

    big = Client(host, port)
    big.expect_event("welcome")
    big.send_frame(TEXT, event_of_size(MAX))
    big.expect_close(1009)
    big.expect_eof(5)

    big = Client(host, port)
    big.expect_event("welcome")
    payload = event_of_size(MAX * 2 + 100)
    big.send_frame(TEXT, payload[:4000], fin=False)
    big.send_frame(CONT, payload[4000:8000], fin=False)
    big.send_frame(CONT, payload[8000:])
    big.expect_close(1009)
    big.expect_eof(5)
    close_all([c])

    # websocketMaxConnections (3)
    clients = [open_with_retry(host, port) for _ in range(3)]
    for client in clients:
        client.expect_event("welcome")
    refused = Client(host, port, expect_status=503)
    check(refused.body == b'{"error":"Service Unavailable","message":"WebSocket connection limit reached"}',
          "limit body %r" % refused.body)
    close_all(clients[:1])
    open_with_retry(host, port).expect_event("welcome")
    close_all(clients[1:])


main(test)
