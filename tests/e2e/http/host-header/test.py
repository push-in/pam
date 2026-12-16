"""Every request reaches PHP with one syntactically valid Host.

PHP and applications build the URL of a request as scheme://HTTP_HOST +
REQUEST_URI, so a Host of "app.test@evil.example" names the host
evil.example and "evil.example/y?" another path, while a weak check such as
str_starts_with($host, 'app.test') passes. RFC 9112 section 3.2 makes the
server answer 400 to an HTTP/1.1 request without Host and to any request with
more than one Host or an invalid one; nginx and Apache do, so an application
behind them never sees these. The value must be uri-host [":" port] of RFC
3986 (no userinfo, path, query, fragment, space or list); HTTP/1.0 may still
omit it. Over HTTP/2 the same rule holds for :authority and host (nghttp2
lets userinfo through).
"""
import json
import os
import socket
import struct
import sys

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403


def exchange(host, port, head):
    """One HTTP/1.x request on a new connection: (status, parsed JSON body or None)."""
    with socket.create_connection((host, port), timeout=10) as sock:
        sock.sendall(head.encode("latin-1"))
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


def http1(host, port, version, hosts):
    lines = ["GET /h HTTP/%s" % version] + ["Host:%s" % value for value in hosts] + ["Connection: close", "", ""]
    return exchange(host, port, "\r\n".join(lines))


def literal(name, value):
    """An HPACK literal field without indexing, new name, no Huffman (short strings only)."""
    name, value = name.encode("latin-1"), value.encode("latin-1")
    assert len(name) < 127 and len(value) < 127
    return b"\x00" + bytes([len(name)]) + name + bytes([len(value)]) + value


def frame(kind, flags, stream, payload):
    return struct.pack(">I", len(payload))[1:] + bytes([kind, flags]) + struct.pack(">I", stream) + payload


REFUSED = "refused before PHP"

# RFC 7541 Appendix A: the static :status entries nghttp2 indexes.
STATIC_STATUS = {8: 200, 9: 204, 10: 206, 11: 304, 12: 400, 13: 404, 14: 500}


def http2(host, port, authority, hosts=()):
    """One h2c (prior knowledge) GET on a new connection: (status, parsed JSON body or None)."""
    fields = literal(":method", "GET") + literal(":scheme", "http") + literal(":path", "/h")
    if authority is not None:
        fields += literal(":authority", authority)
    for value in hosts:
        fields += literal("host", value)
    with socket.create_connection((host, port), timeout=10) as sock:
        sock.sendall(b"PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n" + frame(4, 0, 0, b"") + frame(1, 0x5, 1, fields))
        buffer, status, body = b"", None, b""
        while True:
            while len(buffer) < 9 or len(buffer) < 9 + int.from_bytes(buffer[:3], "big"):
                chunk = sock.recv(65536)
                if not chunk:
                    return REFUSED, None
                buffer += chunk
            length = int.from_bytes(buffer[:3], "big")
            kind, flags = buffer[3], buffer[4]
            stream = struct.unpack(">I", buffer[5:9])[0] & 0x7FFFFFFF
            payload, buffer = buffer[9:9 + length], buffer[9 + length:]
            if kind == 4 and not flags & 1:
                sock.sendall(frame(4, 1, 0, b""))  # SETTINGS ACK
            elif kind == 7 or (stream == 1 and kind == 3):
                return REFUSED, None  # GOAWAY or RST_STREAM: nghttp2 refused the field itself
            elif stream == 1 and kind == 1:
                check(payload[0] & 0x80 and (payload[0] & 0x7F) in STATIC_STATUS,
                      "h2 %r %r: :status not indexed: %r" % (authority, hosts, payload[:8]))
                status = STATIC_STATUS[payload[0] & 0x7F]
            elif stream == 1 and kind == 0:
                body += payload
            if stream == 1 and kind in (0, 1) and flags & 1:
                break
    try:
        payload = json.loads(body) if body else None
    except ValueError:
        payload = None
    return status, payload


# Characters nghttp2's own field check accepts: only the server's check refuses these.
INVALID_FIELD_OK = ["app.test:80x", "app.test:123456", "[::1", "[not-v6]:80", "[v1.x]", "app.test%4", ":80",
                    "app.test,evil.example"]
# nghttp2 refuses some of these itself (a stream or connection error, depending on its version);
# "@" passes the nghttp2 linked by the 2.2.38 release.
INVALID = ["app.test@evil.example", "evil.example/y?", "evil.example#x", "app.test, evil.example", "",
           "ap p.test"] + INVALID_FIELD_OK
VALID = ["app.test", "app.test:8080", "APP.test.:1", "127.0.0.1:3000", "[::1]:3000", "[2001:db8::7]",
         "xn--bcher-kva.example", "a_b-c~d.example", "app.test%2Ecom", "app.test:"]


def test(host, port):
    for hosts in ([], ["app.test", "evil.example"], ["app.test", "app.test"]):
        status, _ = http1(host, port, "1.1", [" " + value for value in hosts])
        check(status == 400, "HTTP/1.1 Host %r: expected 400, got %d" % (hosts, status))
    for value in INVALID:
        for version in ("1.1", "1.0"):
            status, _ = http1(host, port, version, [" " + value])
            check(status == 400, "HTTP/%s Host %r: expected 400, got %d" % (version, value, status))
    status, _ = http1(host, port, "1.0", [" app.test", " evil.example"])
    check(status == 400, "HTTP/1.0 with two Host: expected 400, got %d" % status)

    for value in VALID:
        status, payload = http1(host, port, "1.1", ["  %s \t" % value])
        check(status == 200 and payload is not None and payload["httpHost"] == value,
              "HTTP/1.1 Host %r: %d %r" % (value, status, payload))
    status, payload = http1(host, port, "1.0", [])
    check(status == 200 and payload is not None and payload["httpHost"] in (None, ""),
          "HTTP/1.0 without Host: %d %r" % (status, payload))
    # absolute-form still needs a valid Host field
    status, _ = exchange(host, port, "GET http://app.test/h HTTP/1.1\r\nConnection: close\r\n\r\n")
    check(status == 400, "absolute-form without Host: expected 400, got %d" % status)

    for value in INVALID:
        allowed = (400,) if value in INVALID_FIELD_OK else (400, REFUSED)
        status, _ = http2(host, port, value)
        check(status in allowed, "h2 :authority %r: expected 400, got %r" % (value, status))
        status, _ = http2(host, port, None, [value])
        check(status in allowed, "h2 host %r: expected 400, got %r" % (value, status))
    status, _ = http2(host, port, "app.test", ["app.test", "evil.example"])
    check(status in (400, REFUSED), "h2 with two host fields: expected 400, got %r" % status)
    for value in VALID:
        status, payload = http2(host, port, value)
        check(status == 200 and payload is not None and payload["httpHost"] == value and payload["protocol"] == "HTTP/2",
              "h2 :authority %r: %r %r" % (value, status, payload))
        status, payload = http2(host, port, None, [value])
        check(status == 200 and payload is not None and payload["httpHost"] == value,
              "h2 host %r: %r %r" % (value, status, payload))


main(test)
