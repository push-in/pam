"""h2c on the pool ingress (`pam start --ingress-address`).

Prior knowledge: every stream is proxied to the pool like an HTTP/1.1
request (same forwarded headers, bodies both ways, streaming, cancellation
when the client goes away, header limits). `Upgrade: h2c` is not taken: the
request is served as HTTP/1.1. The reference (Rust 2.2.27) accepted h2c but
answered every routed stream 503; that is what is checked against it.
"""
import hashlib
import json
import os
import socket
import subprocess
import sys
import tempfile
import time

HOST, PORT = sys.argv[1], int(sys.argv[2])
BASE = "http://%s:%d" % (HOST, PORT)
REFERENCE = os.environ.get("PAM_E2E_REFERENCE") == "1"
UNAVAILABLE = b'{"error":"PAM worker pool unavailable"}'
failures = []
work = tempfile.mkdtemp(prefix="ingress-h2c-")


def check(condition, message):
    if not condition:
        failures.append(message)
        print("FAIL " + message)


def curl(path, *args, data=None):
    """(status, http version, lowercase headers, body) of one curl request."""
    headers_file, body_file = os.path.join(work, "headers"), os.path.join(work, "body")
    command = ["curl", "-sS", "--max-time", "20", "-D", headers_file, "-o", body_file,
               "-w", "%{http_code} %{http_version}", *args]
    if data is not None:
        data_file = os.path.join(work, "data")
        with open(data_file, "wb") as handle:
            handle.write(data)
        command += ["--data-binary", "@" + data_file, "-H", "Content-Type: application/octet-stream"]
    result = subprocess.run(command + [BASE + path], capture_output=True, timeout=30)
    status, _, version = result.stdout.decode().partition(" ")
    headers = {}
    if os.path.exists(headers_file):
        with open(headers_file, "rb") as handle:
            for line in handle.read().decode("latin-1").split("\r\n")[1:]:
                name, sep, value = line.partition(":")
                if sep:
                    headers[name.strip().lower()] = value.strip()
    body = b""
    if os.path.exists(body_file):
        with open(body_file, "rb") as handle:
            body = handle.read()
        os.unlink(body_file)
    return status, version, headers, body


H2 = ["--http2-prior-knowledge"]


def hpack_int(value, prefix_bits):
    limit = (1 << prefix_bits) - 1
    if value < limit:
        return bytes([value])
    out, value = [limit], value - limit
    while value >= 128:
        out.append((value & 127) | 128)
        value >>= 7
    return bytes(out + [value])


def literal(name, value):
    """HPACK literal header field without indexing, new name, no Huffman."""
    name, value = name.encode(), value.encode()
    return b"\x00" + hpack_int(len(name), 7) + name + hpack_int(len(value), 7) + value


class H2Conn:
    """A raw cleartext HTTP/2 client (prior knowledge) for what curl cannot do."""

    def __init__(self):
        self.socket = socket.create_connection((HOST, PORT), timeout=10)
        self.buffer = b""
        self.socket.sendall(b"PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n" + self.frame(4, 0, 0, b""))

    @staticmethod
    def frame(kind, flags, stream, payload):
        return len(payload).to_bytes(3, "big") + bytes([kind, flags]) + stream.to_bytes(4, "big") + payload

    def send(self, kind, flags, stream, payload=b""):
        self.socket.sendall(self.frame(kind, flags, stream, payload))

    def request(self, stream, method, path, end_stream=True, fields=()):
        block = b"".join(literal(n, v) for n, v in [(":method", method), (":scheme", "http"), (":path", path),
                                                       (":authority", "%s:%d" % (HOST, PORT)), *fields])
        self.send(1, 0x4 | (0x1 if end_stream else 0), stream, block)

    def next_frame(self, timeout=10.0):
        """(kind, flags, stream, payload, arrival), or None on EOF/timeout."""
        deadline = time.monotonic() + timeout
        while True:
            if len(self.buffer) >= 9:
                length = int.from_bytes(self.buffer[:3], "big")
                if len(self.buffer) >= 9 + length:
                    kind, flags = self.buffer[3], self.buffer[4]
                    stream = int.from_bytes(self.buffer[5:9], "big") & 0x7FFFFFFF
                    payload = self.buffer[9:9 + length]
                    self.buffer = self.buffer[9 + length:]
                    if kind == 4 and not flags & 1:
                        self.send(4, 1, 0)
                    return kind, flags, stream, payload, time.monotonic()
            left = deadline - time.monotonic()
            if left <= 0:
                return None
            self.socket.settimeout(left)
            try:
                chunk = self.socket.recv(65536)
            except socket.timeout:
                return None
            if not chunk:
                return None
            self.buffer += chunk

    def response(self, stream, timeout=10.0):
        """[(kind, flags, payload, arrival)] of one stream until it ends (DATA/HEADERS END_STREAM or RST)."""
        frames = []
        while True:
            frame = self.next_frame(timeout)
            if frame is None:
                return frames
            kind, flags, sid, payload, arrival = frame
            if sid != stream:
                continue
            frames.append((kind, flags, payload, arrival))
            if kind == 3 or (kind in (0, 1) and flags & 1):
                return frames

    def close(self):
        self.socket.close()


def body_of(frames):
    return b"".join(payload for kind, _, payload, _ in frames if kind == 0)


def wait_ready():
    deadline = time.monotonic() + 30
    while time.monotonic() < deadline:
        status, _, _, body = curl("/", "--http1.1")
        if status == "200" and body == b"ok":
            return True
        time.sleep(0.1)
    return False


def reference_checks():
    status, version, headers, body = curl("/headers", *H2)
    check((status, version, body) == ("503", "2", UNAVAILABLE), "rust h2c: %s %s %r" % (status, version, body))
    status, version, _, body = curl("/info", "--http2")
    check((status, version, body) == ("200", "1.1", b"HTTP/1.1 scheme=http"), "rust upgrade: %s %s %r" % (status, version, body))


def headers_parity():
    common = ["-H", "X-Forwarded-For: 6.6.6.6", "-H", "X-Pam-Worker-Pool: forged", "-H", "X-Forwarded-Proto: https",
              "-H", "X-Custom: value", "--cookie", "a=1; b=2"]
    status1, version1, _, body1 = curl("/headers?q=1", "--http1.1", *common)
    status2, version2, headers2, body2 = curl("/headers?q=1", *H2, *common)
    check((status1, version1) == ("200", "1.1"), "h1 /headers: %s %s" % (status1, version1))
    check((status2, version2) == ("200", "2"), "h2c /headers: %s %s %r" % (status2, version2, body2))
    seen1, seen2 = json.loads(body1 or b"{}"), json.loads(body2 or b"{}")
    check(seen1 == seen2, "the pool saw other headers over h2c: %r != %r" % (seen2, seen1))
    expected = {"forwardedFor": HOST, "forwardedProto": "http", "workerPool": "web", "custom": "value",
                "host": "%s:%d" % (HOST, PORT), "query": "q=1", "cookie": "a=1; b=2"}
    check(all(seen2.get(k) == v for k, v in expected.items()), "h2c forwarded headers: %r" % seen2)
    check("date" in headers2 and "connection" not in headers2 and "transfer-encoding" not in headers2,
          "h2c response headers: %r" % headers2)
    status, version, _, body = curl("/info", *H2)
    check((status, version, body) == ("200", "2", b"HTTP/1.1 scheme=http"), "h2c /info: %s %s %r" % (status, version, body))
    # split cookie fields (RFC 9113 8.2.3) reach the pool as one header
    conn = H2Conn()
    conn.request(1, "GET", "/headers", fields=[("cookie", "a=1"), ("cookie", "b=2")])
    seen = json.loads(body_of(conn.response(1)) or b"{}")
    conn.close()
    check(seen.get("cookie") == "a=1; b=2", "split cookies: %r" % seen)
    status, version, headers, _ = curl("/headers", *H2, "--head")  # --head writes the head as the body
    check((status, version) == ("200", "2") and headers.get("content-type", "").startswith("application/json"),
          "h2c HEAD: %s %s %r" % (status, version, headers))


def bodies():
    payload = bytes(range(256)) * 8192  # 2 MiB (maxBodyBytes): twice the connection window
    status, version, _, body = curl("/upload", *H2, data=payload)
    seen = json.loads(body or b"{}")
    check(status == "200" and seen.get("bytes") == len(payload) and seen.get("md5") == hashlib.md5(payload).hexdigest()
          and seen.get("chunked") is None, "h2c upload with content-length: %s %r" % (status, seen))
    # no content-length: the pool gets it chunked
    conn = H2Conn()
    conn.request(1, "POST", "/upload", end_stream=False)
    piece = b"x" * 10000
    for i in range(5):
        conn.send(0, 1 if i == 4 else 0, 1, piece)
    seen = json.loads(body_of(conn.response(1)) or b"{}")
    conn.close()
    check(seen.get("bytes") == 50000 and seen.get("chunked") == "chunked", "h2c upload without length: %r" % seen)
    _, _, _, big1 = curl("/big", "--http1.1")
    status, version, _, big2 = curl("/big", *H2)
    check(status == "200" and len(big2) == 1 << 20 and big2 == big1, "h2c 1 MiB download: %s %d" % (status, len(big2)))


def streaming():
    conn = H2Conn()
    conn.request(1, "GET", "/stream")
    frames = conn.response(1)
    conn.close()
    data = [(payload, arrival) for kind, _, payload, arrival in frames if kind == 0 and payload]
    check(body_of(frames) == b"tick-0\ntick-1\ntick-2\n", "h2c stream body: %r" % body_of(frames))
    if len(data) >= 2:
        check(data[-1][1] - data[0][1] >= 0.3, "h2c stream was buffered: %r" % [(p, round(t - data[0][1], 3)) for p, t in data])
    else:
        check(False, "h2c stream came in %d DATA frame(s)" % len(data))


def multiplexing():
    args = ["curl", "-sS", "--max-time", "20", "-Z", "--parallel-max", "10", *H2, "-w", "%{http_code} %{num_connects}\n"]
    for _ in range(10):
        args += ["-o", "/dev/null", BASE + "/slow"]
    started = time.monotonic()
    result = subprocess.run(args, capture_output=True, timeout=30)
    elapsed = time.monotonic() - started
    lines = result.stdout.decode().split()
    codes, connects = lines[0::2], [int(x) for x in lines[1::2]]
    check(codes == ["200"] * 10 and sum(connects) == 1 and elapsed < 2.5,
          "10 streams on one connection: %r connects=%r in %.2fs" % (codes, connects, elapsed))


def cancellation():
    """A request whose client left is cancelled in the pool like over HTTP/1.1."""
    h1 = socket.create_connection((HOST, PORT), timeout=10)
    h1.sendall(b"GET /hold?id=h1-close HTTP/1.1\r\nHost: x\r\n\r\n")
    reset = H2Conn()
    reset.request(1, "GET", "/hold?id=h2-reset")
    reset.request(3, "GET", "/hold?id=h2-kept")
    closed = H2Conn()
    closed.request(1, "GET", "/hold?id=h2-close")
    time.sleep(0.4)
    h1.close()
    reset.send(3, 0, 1, (8).to_bytes(4, "big"))  # RST_STREAM CANCEL
    closed.close()
    kept = body_of(reset.response(3))
    reset.close()
    check(kept == b"held", "the stream next to a reset one: %r" % kept)
    time.sleep(1.0)
    finished = json.loads(curl("/finished", "--http1.1")[3] or b"[]")
    check("h2-kept" in finished, "finished: %r" % finished)
    h1_cancelled = "h1-close" not in finished
    check(("h2-reset" not in finished) == h1_cancelled and ("h2-close" not in finished) == h1_cancelled,
          "h2c cancellation differs from HTTP/1.1 (h1 cancelled: %s): %r" % (h1_cancelled, finished))
    check(h1_cancelled, "a request whose client left ran to the end: %r" % finished)


def limits():
    many = []
    for i in range(110):
        many += ["-H", "X-Field-%d: v" % i]
    status1 = curl("/headers", "--http1.1", *many)[0]
    status2, version2, _, _ = curl("/headers", *H2, *many)
    check(status1 == "431" and (status2, version2) == ("431", "2"), "110 header fields: h1 %s, h2c %s" % (status1, status2))
    status, version, _, body = curl("/headers", *H2)
    check(status == "200", "after a refused stream: %s" % status)


def upgrade():
    status, version, _, body = curl("/info", "--http2")
    check((status, version, body) == ("200", "1.1", b"HTTP/1.1 scheme=http"), "Upgrade: h2c: %s %s %r" % (status, version, body))
    status, version, _, body = curl("/upload", "--http2", data=b"hello")
    seen = json.loads(body or b"{}")
    check(status == "200" and version == "1.1" and seen.get("bytes") == 5, "Upgrade: h2c with a body: %s %s %r" % (status, version, seen))


if not wait_ready():
    print("the pool behind the ingress never answered 200")
    sys.exit(1)
if REFERENCE:
    reference_checks()
else:
    headers_parity()
    bodies()
    streaming()
    multiplexing()
    cancellation()
    limits()
    upgrade()
if failures:
    sys.exit(1)
print("ok")
