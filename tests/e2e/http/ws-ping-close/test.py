"""Ping/pong and the close handshake: codes, application close, protocol errors."""
import os
import sys

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403
import struct  # noqa: E402


def fresh(host, port):
    c = Client(host, port)
    c.expect_event("welcome")
    return c


def test(host, port):
    c = fresh(host, port)
    c.send_frame(PING, b"hello")
    pong = c.recv_frame()
    check(pong.opcode == PONG and pong.payload == b"hello", "pong %r" % pong)
    c.send_frame(PING, b"")
    check(c.recv_frame().payload == b"", "empty pong")
    c.send_frame(PONG, b"unsolicited")  # ignored
    c.send_event("echo", 1)
    check(c.expect_event("echo") == 1, "still open after an unsolicited pong")

    # client initiated close: echoed, then the server closes TCP
    for code in (1000, 1001, 3000, 4999):
        c = fresh(host, port)
        c.send_frame(CLOSE, struct.pack("!H", code) + b"bye")
        frame = c.expect_close(code)
        check(frame is None or frame.close_reason() == "bye", "close echo reason %r" % frame)
        c.expect_eof(5)
    c = fresh(host, port)
    c.send_frame(CLOSE, b"")
    c.expect_close()
    c.expect_eof(5)

    # application close: 1000 "application close", then TCP closes after our reply
    c = fresh(host, port)
    c.send_event("bye")
    c.expect_close(1000, reason="application close")
    c.send_frame(CLOSE, struct.pack("!H", 1000))
    c.expect_eof(5)

    # protocol errors close the connection with the matching code
    cases = [
        (lambda c: c.send_frame(CLOSE, struct.pack("!H", 1005)), 1002),
        (lambda c: c.send_frame(CLOSE, struct.pack("!H", 999)), 1002),
        (lambda c: c.send_frame(CLOSE, b"\x03"), 1002),
        (lambda c: c.send_frame(TEXT, b'{"event":"echo","data":"\xff"}'), 1007),
        (lambda c: c.send_frame(TEXT, b"{}", mask=False), 1002),
        (lambda c: c.send_frame(TEXT, b"{}", rsv1=True), 1002),
        (lambda c: c.send_frame(3, b"{}"), 1003),
        (lambda c: c.send_frame(PING, b"x" * 126), 1002),
        (lambda c: c.sock.sendall(b"\xa1\x80\x00\x00\x00\x00"), 1002),  # RSV2
    ]
    for index, (send, code) in enumerate(cases):
        c = fresh(host, port)
        send(c)
        try:
            c.expect_close(code)
        except Failure as error:
            raise Failure("protocol case %d: %s" % (index, error))
        c.expect_eof(5)


main(test)
