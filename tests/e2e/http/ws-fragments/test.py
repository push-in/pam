"""Fragmented messages, control frames between fragments, invalid continuations."""
import os
import sys

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403



def test(host, port):
    c = Client(host, port)
    c.expect_event("welcome")
    c.send_frame(TEXT, b'{"event":"ec', fin=False)
    c.send_frame(PING, b"mid")
    c.send_frame(CONT, b'ho","data":"fr', fin=False)
    c.send_frame(CONT, b'agmented"}')
    pong = c.recv_frame()
    check(pong.opcode == PONG and pong.payload == b"mid", "pong between fragments %r" % pong)
    check(c.expect_event("echo") == "fragmented", "fragmented text")

    data = os.urandom(1000)
    c.send_frame(BINARY, data[:10], fin=False)
    c.send_frame(CONT, data[10:500], fin=False)
    c.send_frame(CONT, b"", fin=False)
    c.send_frame(CONT, data[500:])
    opcode, payload = c.recv_message()
    check(opcode == BINARY and payload == data[::-1], "fragmented binary")

    # a UTF-8 sequence split across fragments is valid
    text = '{"event":"echo","data":"\u00e9\u20ac"}'.encode()
    split = text.index(b"\xe2") + 1
    c.send_frame(TEXT, text[:split], fin=False)
    c.send_frame(CONT, text[split:])
    check(c.expect_event("echo") == "\u00e9\u20ac", "split UTF-8")

    # continuation without a started message
    bad = Client(host, port)
    bad.expect_event("welcome")
    bad.send_frame(CONT, b"x")
    bad.expect_close(1002)

    # a new data frame while a message is open
    bad = Client(host, port)
    bad.expect_event("welcome")
    bad.send_frame(TEXT, b"{", fin=False)
    bad.send_frame(TEXT, b"{}")
    bad.expect_close(1002)

    # a fragmented control frame
    bad = Client(host, port)
    bad.expect_event("welcome")
    bad.send_frame(PING, b"x", fin=False)
    bad.expect_close(1002)


main(test)
