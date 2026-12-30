"""Clients for check.sh: each scenario ends with a fatal error after
fastcgi_finish_request(), and the worker it ran on is replaced."""
import socket
import struct
import sys
import time

HOST, PORT = "127.0.0.1", int(sys.argv[1])


def literal(name, value):
    """HPACK literal header field without indexing, new name, no Huffman (short fields)."""
    name, value = name.encode(), value.encode()
    return b"\x00" + bytes([len(name)]) + name + bytes([len(value)]) + value


def frame(kind, flags, stream, payload=b""):
    return len(payload).to_bytes(3, "big") + bytes([kind, flags]) + stream.to_bytes(4, "big") + payload


def get(stream, path):
    block = b"".join(literal(n, v) for n, v in [(":method", "GET"), (":scheme", "http"), (":path", path),
                                                   (":authority", "%s:%d" % (HOST, PORT))])
    return frame(1, 0x4 | 0x1, stream, block)


def read_all(sock):
    data = b""
    while True:
        chunk = sock.recv(65536)
        if not chunk:
            return data
        data += chunk


def wait_served():
    deadline = time.monotonic() + 20
    while time.monotonic() < deadline:
        try:
            with socket.create_connection((HOST, PORT), timeout=5) as sock:
                sock.sendall(b"GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
                if read_all(sock).endswith(b"\r\n\r\nok"):
                    return
        except OSError:
            pass
        time.sleep(0.1)
    sys.exit("the server did not answer after the fatal error")


def pipelined_scrape():
    with socket.create_connection((HOST, PORT), timeout=10) as sock:
        sock.sendall(b"GET /resumed-then-fail HTTP/1.1\r\nHost: x\r\n\r\n"
                     b"GET /_metrics HTTP/1.1\r\nHost: x\r\nAuthorization: Bearer reentry-e2e-token\r\n"
                     b"Connection: close\r\n\r\n")
        data = read_all(sock)
    if data.count(b"HTTP/1.1 200") != 2 or b"answered" not in data or b"pam_http_requests_total" not in data:
        sys.exit("pipelined scrape: %r" % data[:400])


def reset_stream():
    conn = socket.create_connection((HOST, PORT), timeout=10)
    conn.sendall(b"PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n" + frame(4, 0, 0) + get(1, "/parked"))
    time.sleep(0.3)
    conn.sendall(get(3, "/busy-then-fail"))
    time.sleep(0.2)
    conn.setsockopt(socket.SOL_SOCKET, socket.SO_LINGER, struct.pack("ii", 1, 0))
    conn.close()  # RST while stream 3 is busy in PHP


wait_served()
pipelined_scrape()
wait_served()
reset_stream()
wait_served()
