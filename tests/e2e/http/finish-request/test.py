"""fastcgi_finish_request() over HTTP/1.1: timing, keep-alive, body and uploads after the response."""
import hashlib
import os
import socket
import sys
import time

HOST, PORT = sys.argv[1], int(sys.argv[2])


def connect():
    return socket.create_connection((HOST, PORT), timeout=10)


def read_response(sock, buffer=b""):
    while b"\r\n\r\n" not in buffer:
        data = sock.recv(65536)
        if not data:
            raise AssertionError("connection closed before the head")
        buffer += data
    head, rest = buffer.split(b"\r\n\r\n", 1)
    lines = head.decode("latin-1").split("\r\n")
    status = int(lines[0].split(" ")[1])
    headers = {}
    for line in lines[1:]:
        name, value = line.split(":", 1)
        headers[name.strip().lower()] = value.strip()
    if headers.get("transfer-encoding") == "chunked":
        body = b""
        while True:
            while b"\r\n" not in rest:
                rest += sock.recv(65536)
            size_line, rest = rest.split(b"\r\n", 1)
            size = int(size_line, 16)
            while len(rest) < size + 2:
                rest += sock.recv(65536)
            body += rest[:size]
            rest = rest[size + 2:]
            if size == 0:
                break
    else:
        length = int(headers.get("content-length", "0"))
        while len(rest) < length:
            data = sock.recv(65536)
            if not data:
                raise AssertionError("connection closed in the body")
            rest += data
        body, rest = rest[:length], rest[length:]
    return status, headers, body, rest


def request(sock, method, target, body=b"", headers=None):
    lines = [f"{method} {target} HTTP/1.1", f"Host: {HOST}:{PORT}"]
    for name, value in (headers or {}).items():
        lines.append(f"{name}: {value}")
    if body or method == "POST":
        lines.append(f"Content-Length: {len(body)}")
    return ("\r\n".join(lines) + "\r\n\r\n").encode() + body


def expect(condition, message):
    if not condition:
        raise AssertionError(message)


def log():
    with connect() as sock:
        sock.sendall(request(sock, "GET", "/log"))
        status, _, body, _ = read_response(sock)
        expect(status == 200, f"/log status {status}")
        return body.decode()


expect(log() == "boot=false", "fastcgi_finish_request() outside a request must return false")

# 1. The client has the response before the handler's 1 s of work; the next
#    request on the same connection waits for the handler to end.
with connect() as sock:
    started = time.monotonic()
    sock.sendall(request(sock, "GET", "/basic?ms=1000&tag=t1"))
    status, headers, body, rest = read_response(sock)
    answered = time.monotonic() - started
    expect(status == 201 and body == b"ok", f"/basic: {status} {body!r}")
    expect(headers.get("x-finish") == "yes" and "x-late" not in headers, f"/basic headers {headers}")
    expect(headers.get("content-length") == "2", f"/basic content-length {headers}")
    expect(answered < 0.3, f"/basic answered after {answered:.3f}s")
    sock.sendall(request(sock, "GET", "/log"))
    status, _, body, _ = read_response(sock, rest)
    waited = time.monotonic() - started
    expect(body == b"basic t1 first=true second=false", f"/log after /basic: {body!r}")
    expect(waited >= 0.95, f"the next request ran {waited:.3f}s after the first, before its handler ended")
    print(f"basic: answered in {answered * 1000:.1f} ms, next request at {waited * 1000:.0f} ms")

    sock.sendall(request(sock, "GET", "/buffers"))
    status, _, body, rest = read_response(sock)
    expect(body == b"aB", f"/buffers body {body!r}")
    sock.sendall(request(sock, "GET", "/below-capture"))
    status, _, body, rest = read_response(sock, rest)
    expect(body == b"one;two", f"/below-capture body {body!r}")
    sock.sendall(request(sock, "GET", "/response-object"))
    status, headers, body, rest = read_response(sock, rest)
    expect(status == 202 and body == b'{"answer":42}' and headers.get("x-object") == "1",
           f"/response-object {status} {headers} {body!r}")
expect(log() == "buffers level-after=1", "buffers log")

# 2. A handler that waits (Fiber) after finishing frees the worker for others.
with connect() as sock:
    started = time.monotonic()
    sock.sendall(request(sock, "GET", "/after-wait?ms=600&tag=t2"))
    status, _, body, _ = read_response(sock)
    answered = time.monotonic() - started
    expect(body == b"before;after", f"/after-wait body {body!r}")
    expect(answered < 0.3, f"/after-wait answered after {answered:.3f}s")
    expect(log() == "", "the other request must run while the finished one waits")
    time.sleep(0.8)
    expect(log() == "after-wait t2 resumed", "after-wait log")

# 3. A started stream ends at fastcgi_finish_request().
with connect() as sock:
    started = time.monotonic()
    sock.sendall(request(sock, "GET", "/stream?ms=500&tag=t3"))
    status, headers, body, _ = read_response(sock)
    answered = time.monotonic() - started
    expect(headers.get("transfer-encoding") == "chunked" and body == b"chunk;tail", f"/stream {headers} {body!r}")
    expect(answered < 0.3, f"/stream answered after {answered:.3f}s")
expect(log() == "stream t3 done", "stream log")

# 3b. flush() streamed a first chunk: fastcgi_finish_request() sends the rest
#     and the final chunk before the handler's work; a flush() afterwards is a no-op.
with connect() as sock:
    started = time.monotonic()
    sock.sendall(request(sock, "GET", "/flush-then-finish?ms=1000&tag=t3b"))
    status, headers, body, rest = read_response(sock)
    answered = time.monotonic() - started
    expect(status == 200 and headers.get("transfer-encoding") == "chunked" and body == b"one;two",
           f"/flush-then-finish {status} {headers} {body!r}")
    expect(answered < 0.3, f"/flush-then-finish answered (final chunk) after {answered:.3f}s")
    sock.sendall(request(sock, "GET", "/log"))
    status, _, body, _ = read_response(sock, rest)
    waited = time.monotonic() - started
    expect(body == b"flush-then-finish t3b finished=true", f"/log after /flush-then-finish: {body!r}")
    expect(waited >= 0.95, f"the next request ran {waited:.3f}s after /flush-then-finish, before its handler ended")
    print(f"flush-then-finish: answered in {answered * 1000:.1f} ms, next request at {waited * 1000:.0f} ms")

    sock.sendall(request(sock, "GET", "/finish-then-flush?tag=t3c"))
    status, headers, body, rest = read_response(sock)
    expect(status == 200 and body == b"ok" and headers.get("content-length") == "2"
           and "transfer-encoding" not in headers, f"/finish-then-flush {status} {headers} {body!r}")
    sock.sendall(request(sock, "GET", "/log"))
    status, _, body, _ = read_response(sock, rest)
    expect(body == b"finish-then-flush t3c error=NULL", f"/log after /finish-then-flush: {body!r}")

# 4. Pipelined POSTs: the second request reuses the connection's buffer while
#    the first handler still reads its own body.
first, second = os.urandom(60000), os.urandom(60000)
with connect() as sock:
    sock.sendall(request(sock, "POST", "/body?ms=300&tag=p1", first,
                         {"Content-Type": "application/octet-stream"})
                 + request(sock, "POST", "/body?ms=300&tag=p2", second,
                           {"Content-Type": "application/octet-stream"}))
    status, _, body, rest = read_response(sock)
    expect(body == b"got 60000", f"/body 1 {body!r}")
    status, _, body, _ = read_response(sock, rest)
    expect(body == b"got 60000", f"/body 2 {body!r}")
entries = sorted(log().split("\n"))
expected = sorted([f"body p1 {hashlib.sha1(first).hexdigest()}", f"body p2 {hashlib.sha1(second).hexdigest()}"])
expect(entries == expected, f"body log {entries} != {expected}")

# 5. A streamed multipart upload: the file stays until the handler ends.
content = os.urandom(70000)
boundary = "pamfinish1465"
multipart = (f"--{boundary}\r\nContent-Disposition: form-data; name=\"doc\"; filename=\"a.bin\"\r\n"
             f"Content-Type: application/octet-stream\r\n\r\n").encode() + content + f"\r\n--{boundary}--\r\n".encode()
with connect() as sock:
    sock.sendall(request(sock, "POST", "/upload?ms=300&tag=u1", multipart,
                         {"Content-Type": f"multipart/form-data; boundary={boundary}"}))
    status, _, body, rest = read_response(sock)
    expect(body == b"upload 70000", f"/upload body {body!r}")
    # the same connection serves the next request while the handler still holds the file
    sock.sendall(request(sock, "GET", "/log"))
    status, _, body, _ = read_response(sock, rest)
    parts = body.decode().split(" ")
    expect(parts[:3] == ["upload", "u1", hashlib.sha1(content).hexdigest()], f"/upload log {body!r}")
    expect(not os.path.exists(parts[3]), f"upload {parts[3]} survived the request")

# 6. An exception after the response is logged; the worker serves on.
with connect() as sock:
    sock.sendall(request(sock, "GET", "/throw-after"))
    status, _, body, _ = read_response(sock)
    expect(status == 200 and body == b"answered", f"/throw-after {status} {body!r}")
expect(log() == "", "worker after /throw-after")
print("ok")
