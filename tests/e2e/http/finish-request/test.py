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
        name = name.strip().lower()
        # a repeated field reads as one list, so a duplicate shows
        headers[name] = f"{headers[name]}, {value.strip()}" if name in headers else value.strip()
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


def suspends():
    """ResponseEnd suspensions since the last call (see server.php)."""
    with connect() as sock:
        sock.sendall(request(sock, "GET", "/suspends"))
        status, _, body, _ = read_response(sock)
        expect(status == 200, f"/suspends status {status}")
        return int(body)


def wait_log(expected, seen=(), timeout=10.0):
    """Reads /log until it has held exactly `expected` (a list of entries, in
    any order). A finished handler goes on in the same worker, and other
    requests may run before it does (fastcgi_finish_request() hands the
    response to the transport, like any wait), so nothing here assumes the
    handler's work holds the worker."""
    seen = [entry for entry in seen if entry != ""]
    deadline = time.monotonic() + timeout
    while True:
        seen += [entry for entry in log().split("\n") if entry != ""]
        if sorted(seen) == sorted(expected) or len(seen) > len(expected) or time.monotonic() > deadline:
            expect(sorted(seen) == sorted(expected), f"log {seen} != {expected}")
            return
        time.sleep(0.02)


expect(log() == "boot=false", "fastcgi_finish_request() outside a request must return false")

# 1. The client has the response before the handler's 1 s of work, and the
#    connection serves the next request.
with connect() as sock:
    started = time.monotonic()
    sock.sendall(request(sock, "GET", "/basic?ms=1000&tag=t1"))
    status, headers, body, rest = read_response(sock)
    answered = time.monotonic() - started
    expect(status == 201 and body == b"ok", f"/basic: {status} {body!r}")
    expect(headers.get("x-finish") == "yes" and "x-late" not in headers, f"/basic headers {headers}")
    expect(headers.get("content-length") == "2", f"/basic content-length {headers}")
    expect(headers.get("content-type") == "text/plain; charset=utf-8", f"/basic content-type {headers}")
    expect(answered < 0.5, f"/basic answered after {answered:.3f}s, before 1 s of work ended")
    sock.sendall(request(sock, "GET", "/log"))
    status, _, body, rest = read_response(sock, rest)
    expect(status == 200, f"/log on the connection after /basic: {status}")
    early = body.decode().split("\n")
    print(f"basic: answered in {answered * 1000:.1f} ms")
wait_log(["basic t1 first=true second=false"], early)
with connect() as sock:
    sock.sendall(request(sock, "GET", "/buffers"))
    status, _, body, rest = read_response(sock)
    expect(body == b"aB", f"/buffers body {body!r}")
    sock.sendall(request(sock, "GET", "/below-capture"))
    status, _, body, rest = read_response(sock, rest)
    expect(body == b"one;two", f"/below-capture body {body!r}")
    sock.sendall(request(sock, "GET", "/typed"))
    status, headers, body, rest = read_response(sock, rest)
    expect(status == 200 and body == b"{}" and headers.get("content-type") == "application/json",
           f"/typed: header() keeps its content type, once: {status} {headers} {body!r}")
    sock.sendall(request(sock, "GET", "/response-object"))
    status, headers, body, rest = read_response(sock, rest)
    expect(status == 202 and body == b'{"answer":42}' and headers.get("x-object") == "1",
           f"/response-object {status} {headers} {body!r}")
wait_log(["buffers level-after=1"])
# A plain response goes out during the call: no suspension, no second dispatch step.
expect(suspends() == 0, "fastcgi_finish_request() of a plain response must not suspend the Fiber")

# 2. A handler that waits (Fiber) after finishing frees the worker for others.
with connect() as sock:
    started = time.monotonic()
    sock.sendall(request(sock, "GET", "/after-wait?ms=2000&tag=t2"))
    status, _, body, _ = read_response(sock)
    answered = time.monotonic() - started
    expect(body == b"before;after", f"/after-wait body {body!r}")
    expect(answered < 0.5, f"/after-wait answered after {answered:.3f}s")
    expect(log() == "", "the other request must run while the finished one waits")
    expect(time.monotonic() - started < 2.0, "the check above ran after the wait ended")
    wait_log(["after-wait t2 resumed"])
expect(suspends() == 0, "/after-wait: the response must go out during the resumed step")

# 3. A started stream ends at fastcgi_finish_request().
with connect() as sock:
    started = time.monotonic()
    sock.sendall(request(sock, "GET", "/stream?ms=500&tag=t3"))
    status, headers, body, _ = read_response(sock)
    answered = time.monotonic() - started
    expect(headers.get("transfer-encoding") == "chunked" and body == b"chunk;tail", f"/stream {headers} {body!r}")
    expect(answered < 0.3, f"/stream answered after {answered:.3f}s")
wait_log(["stream t3 done"])
# A started stream still ends through the suspension.
expect(suspends() == 1, "/stream: the end of a started stream goes through one suspension")

# 3b. flush() streamed a first chunk: fastcgi_finish_request() sends the rest
#     and the final chunk before the handler's work; a flush() afterwards is a no-op.
with connect() as sock:
    started = time.monotonic()
    sock.sendall(request(sock, "GET", "/flush-then-finish?ms=1000&tag=t3b"))
    status, headers, body, rest = read_response(sock)
    answered = time.monotonic() - started
    expect(status == 200 and headers.get("transfer-encoding") == "chunked" and body == b"one;two",
           f"/flush-then-finish {status} {headers} {body!r}")
    expect(answered < 0.5, f"/flush-then-finish answered (final chunk) after {answered:.3f}s")
    print(f"flush-then-finish: answered in {answered * 1000:.1f} ms")
    wait_log(["flush-then-finish t3b finished=true"])

    sock.sendall(request(sock, "GET", "/finish-then-flush?tag=t3c", b"", None))
    status, headers, body, rest = read_response(sock, rest)
    expect(status == 200 and body == b"ok" and headers.get("content-length") == "2"
           and "transfer-encoding" not in headers, f"/finish-then-flush {status} {headers} {body!r}")
wait_log(["finish-then-flush t3c error=NULL"])
expect(suspends() == 1, "only /flush-then-finish (a started stream) suspends")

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
wait_log([f"body p1 {hashlib.sha1(first).hexdigest()}", f"body p2 {hashlib.sha1(second).hexdigest()}"])
expect(suspends() == 0, "pipelined /body: no suspension")

# 4b. A pipelined request after the one that finishes early: the server
#     batches the answers to pipelined requests into one write, but the
#     answer fastcgi_finish_request() hands over leaves during the call,
#     before the handler's 2 s of work and before the next request is served.
with connect() as sock:
    started = time.monotonic()
    sock.sendall(request(sock, "GET", "/basic?ms=2000&tag=pp1") + request(sock, "GET", "/response-object"))
    status, _, body, rest = read_response(sock)
    answered = time.monotonic() - started
    expect(status == 201 and body == b"ok", f"pipelined /basic: {status} {body!r}")
    expect(answered < 0.5, f"pipelined /basic answered after {answered:.3f}s, before 2 s of work ended")
    status, _, body, _ = read_response(sock, rest)
    expect(status == 202 and body == b'{"answer":42}', f"pipelined /response-object: {status} {body!r}")
    print(f"pipelined basic: answered in {answered * 1000:.1f} ms")
wait_log(["basic pp1 first=true second=false"])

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
    expect(status == 200, f"/log on the connection after /upload: {status}")
entries = [] if body == b"" else [body.decode()]
deadline = time.monotonic() + 10
while not entries and time.monotonic() < deadline:
    entries = [entry for entry in log().split("\n") if entry != ""]
    time.sleep(0.02)
expect(len(entries) == 1, f"/upload log {entries}")
parts = entries[0].split(" ")
expect(parts[:3] == ["upload", "u1", hashlib.sha1(content).hexdigest()], f"/upload log {entries}")
# end_request() deletes the files the handler did not move, once it returns
deadline = time.monotonic() + 10
while os.path.exists(parts[3]) and time.monotonic() < deadline:
    time.sleep(0.02)
expect(not os.path.exists(parts[3]), f"upload {parts[3]} survived the request")

# 5b. The server sends a response only for the request whose PHP call is
#     running: another in-flight request's id gets nothing on either
#     connection.
with connect() as held, connect() as other:
    held.sendall(request(held, "GET", "/hold?ms=300"))
    time.sleep(0.1)
    other.sendall(request(other, "GET", "/other-request"))
    status, _, body, _ = read_response(other)
    expect((status, body) == (200, b"sent=false"), f"/other-request {status} {body!r}")
    status, _, body, _ = read_response(held)
    expect((status, body) == (200, b"held"), f"/hold after /other-request {status} {body!r}")
with connect() as sock:
    sock.sendall(request(sock, "GET", "/other-request?own=1"))
    status, _, body, _ = read_response(sock)
    expect((status, body) == (200, b"injected"), f"/other-request?own=1 {status} {body!r}")

# 6. An exception after the response is logged; the worker serves on.
with connect() as sock:
    sock.sendall(request(sock, "GET", "/throw-after"))
    status, _, body, _ = read_response(sock)
    expect(status == 200 and body == b"answered", f"/throw-after {status} {body!r}")
expect(log() == "", "worker after /throw-after")
print("ok")
