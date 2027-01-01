"""fastcgi_finish_request() writes the response from PHP's stack; a connection
that is gone by then closes during the call. Its other HTTP/2 streams are
cancelled after the call, never nested in it: the call keeps its request's
environment and INI, and the cancelled request's cleanup does not run
inside it."""
import socket
import struct
import sys
import time

HOST, PORT = sys.argv[1], int(sys.argv[2])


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


def frame(kind, flags, stream, payload=b""):
    return len(payload).to_bytes(3, "big") + bytes([kind, flags]) + stream.to_bytes(4, "big") + payload


def get(stream, path):
    block = b"".join(literal(n, v) for n, v in [(":method", "GET"), (":scheme", "http"), (":path", path),
                                                   (":authority", "%s:%d" % (HOST, PORT))])
    return frame(1, 0x4 | 0x1, stream, block)


def http1(path):
    with socket.create_connection((HOST, PORT), timeout=10) as sock:
        sock.sendall(("GET %s HTTP/1.1\r\nHost: %s:%d\r\nConnection: close\r\n\r\n" % (path, HOST, PORT)).encode())
        data = b""
        while True:
            chunk = sock.recv(65536)
            if not chunk:
                break
            data += chunk
    head, _, body = data.partition(b"\r\n\r\n")
    return head, body.decode()


conn = socket.create_connection((HOST, PORT), timeout=10)
conn.sendall(b"PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n" + frame(4, 0, 0) + get(1, "/parked?tag=r1"))
time.sleep(0.3)  # stream 1 waits in its delay()
conn.sendall(get(3, "/cpu-then-finish?ms=600&tag=r3"))
time.sleep(0.2)  # stream 3 is busy in PHP: the reset arrives before its response is written
conn.setsockopt(socket.SOL_SOCKET, socket.SO_LINGER, struct.pack("ii", 1, 0))
conn.close()  # RST

expected = {
    "cpu-then-finish r3 uri=/cpu-then-finish?ms=600&tag=r3 tag=r3 precision=7",
    "parked r1 cancelled inside-finish=false",
}
seen = []
deadline = time.monotonic() + 10
while time.monotonic() < deadline and not expected <= set(seen):
    _, body = http1("/log")
    seen += [line for line in body.split("\n") if line]
    time.sleep(0.05)
if not expected <= set(seen):
    print("log: %r" % seen)
    sys.exit(1)
# the worker is still the same, usable one
head, body = http1("/basic?ms=1&tag=after-reset")
if not head.startswith(b"HTTP/1.1 201") or body != "ok":
    print("after the reset: %r %r" % (head, body))
    sys.exit(1)
print("h2 reset: the stream was cancelled after the call")
