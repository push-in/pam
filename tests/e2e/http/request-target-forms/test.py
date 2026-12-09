"""Request targets that are not origin-form never reach PHP as they came.

PHP and applications build the URL of a request as scheme://Host + target, so
a target such as "@evil.example/x" after "Host: app.test" names the host
evil.example, ".evil.example/x" the host app.test.evil.example and ":1234/x"
another port, while the Host header an application may check stays
app.test. Like the Rust runtime (hyper), the server answers 400 to every
target that is not origin-form ("/..."), asterisk-form ("*", with OPTIONS
only) or absolute-form ("http://host/..." or "https://..."), and hands an
absolute-form target to PHP as its path and query, with the Host header
unchanged.

The path PHP routes on is the target up to "?": "//evil.example/admin" is
not the path "/admin" (parse_url() read it as a network-path reference, so a
proxy that guards "/admin" let it through to the "/admin" route).
"""
import json
import os
import socket
import sys

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403


def exchange(host, port, request_line, host_header="app.test"):
    """One request on a new connection: (status, parsed JSON body or None)."""
    with socket.create_connection((host, port), timeout=10) as sock:
        sock.sendall(request_line.encode("latin-1") + ("\r\nHost: %s\r\nConnection: close\r\n\r\n" % host_header).encode())
        data = b""
        while True:
            chunk = sock.recv(65536)
            if not chunk:
                break
            data += chunk
    head, _, body = data.partition(b"\r\n\r\n")
    status = int(head.split(b" ", 2)[1])
    try:
        payload = json.loads(body) if body else None
    except ValueError:
        payload = None
    return status, payload


def test(host, port):
    for target in ("@evil.example/x", ".evil.example/x", ":1234/x", "evil", "evil.example:443",
                   "http:///x", "mailto:someone@evil.example", "1http://evil.example/x",
                   "ftp://evil.example/x", "ws://evil.example/x", "*"):
        status, _ = exchange(host, port, "GET %s HTTP/1.1" % target)
        check(status == 400, "GET %s: expected 400, got %d" % (target, status))

    expected = {
        "/ok?a=1": ("/ok", "/ok?a=1"),
        "//evil.example/admin": ("//evil.example/admin", "//evil.example/admin"),
        "/f?a=1#frag": ("/f", "/f?a=1#frag"),
        "http://evil.example/x?a=1": ("/x", "/x?a=1"),
        "HTTPS://evil.example": ("/", "/"),
        "http://evil.example?q=1": ("/", "/?q=1"),
        "http://user@evil.example:8080/y": ("/y", "/y"),
    }
    for target, (path, request_uri) in expected.items():
        status, payload = exchange(host, port, "GET %s HTTP/1.1" % target)
        check(status == 200, "GET %s: expected 200, got %d" % (target, status))
        check(payload is not None and payload["path"] == path and payload["requestUri"] == request_uri
              and payload["httpHost"] == "app.test",
              "GET %s: PHP saw %r" % (target, payload))

    status, payload = exchange(host, port, "OPTIONS * HTTP/1.1")
    check(status == 200 and payload is not None and payload["requestUri"] == "*", "OPTIONS *: %d %r" % (status, payload))


main(test)
