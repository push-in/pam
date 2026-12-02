"""Handshake: accept digest, response headers, rejections, origins, routing."""
import os
import sys

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403


UPGRADE = [("Upgrade", "websocket"), ("Connection", "Upgrade")]
KEY = ("Sec-WebSocket-Key", "dGhlIHNhbXBsZSBub25jZQ==")
V13 = ("Sec-WebSocket-Version", "13")


def rejected(host, port, path, headers, status, body, json_type):
    sock, got, response_headers, rest = http_request(host, port, path, headers)
    payload = read_body(sock, response_headers, rest)
    sock.close()
    check(got == status, "%s: status %d != %d" % (path, got, status))
    check(payload == body, "%s: body %r != %r" % (path, payload, body))
    if json_type:
        check(response_headers.get("content-type") == "application/json; charset=utf-8", "content type %r" % response_headers)


def test(host, port):
    # RFC 6455 section 1.3 sample key
    c = Client(host, port, key="dGhlIHNhbXBsZSBub25jZQ==")
    check(c.headers["sec-websocket-accept"] == "s3pPLMBiTxaQ9kYGzzhZRbK+xOo=", "accept %r" % c.headers)
    check(c.headers.get("connection") == "upgrade", "connection header %r" % c.headers)
    check("date" in c.headers, "date header missing")
    check("sec-websocket-extensions" not in c.headers, "no extension was offered")
    welcome = c.expect_event("welcome")
    check(welcome["id"].startswith("socket-") and welcome["resumeToken"] is None, "welcome %r" % welcome)
    second = Client(host, port).expect_event("welcome")
    check(second["id"] != welcome["id"], "socket ids must be unique")

    rejected(host, port, "/ws", UPGRADE + [V13], 400, b"", False)
    rejected(host, port, "/ws", UPGRADE + [KEY, ("Sec-WebSocket-Version", "8")], 400, b"", False)
    rejected(host, port, "/ws", [], 400, b"", False)
    rejected(host, port, "/ws?x=1", [KEY, V13], 400, b"", False)
    rejected(host, port, "/ws", UPGRADE + [KEY, V13, ("Origin", "https://evil.example")], 403,
             b'{"error":"Forbidden","message":"WebSocket origin is not allowed"}', True)

    # a listed origin (any case) and a page of the same host are allowed
    Client(host, port, headers=[("Origin", "https://APP.example")]).expect_event("welcome")
    Client(host, port, headers=[("Origin", "http://%s:%d" % (host, port))]).expect_event("welcome")
    # any Upgrade token on /ws is a WebSocket upgrade; other paths stay HTTP
    Client(host, port, headers=[]).expect_event("welcome")
    other = Client(host, port, path="/other", expect_status=200)
    check(other.body == b"ok", "upgrade on another path must reach the app: %r" % other.body)
    slash = Client(host, port, path="/ws/", expect_status=200)
    check(slash.body == b"ok", "/ws/ is not the WebSocket route: %r" % slash.body)


main(test)
