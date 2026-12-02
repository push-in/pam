#!/usr/bin/env python3
"""Scenario driver for the valgrind run (stdlib only): N requests per scenario.

    drive.py PORT N

Scenarios: text/json keep-alive, POST echo (length and chunked), async
sleep, streams, many-part responses, client disconnects mid-request /
mid-suspension / mid-stream, and invalid requests. Prints per-scenario
counts and "PASS|FAIL drive ...".
"""
import socket
import struct
import sys
import time

HOST = "127.0.0.1"


def connect(port, timeout=60):
    s = socket.create_connection((HOST, port), timeout=timeout)
    s.setsockopt(socket.IPPROTO_TCP, socket.TCP_NODELAY, 1)
    return s


def read_response(s):
    """Reads one response (content-length or chunked) from a keep-alive socket."""
    data = b""
    while b"\r\n\r\n" not in data:
        chunk = s.recv(65536)
        if not chunk:
            raise ConnectionError("closed before the head")
        data += chunk
    head, rest = data.split(b"\r\n\r\n", 1)
    lower = head.lower()
    status = int(head[9:12])
    if b"transfer-encoding: chunked" in lower:
        while not rest.endswith(b"0\r\n\r\n"):
            chunk = s.recv(65536)
            if not chunk:
                raise ConnectionError("closed mid-body")
            rest += chunk
        return status, rest
    length = 0
    for line in lower.split(b"\r\n"):
        if line.startswith(b"content-length:"):
            length = int(line.split(b":")[1])
    while len(rest) < length:
        chunk = s.recv(65536)
        if not chunk:
            raise ConnectionError("closed mid-body")
        rest += chunk
    return status, rest


def keepalive(port, requests, n):
    ok = 0
    s = connect(port)
    for i in range(n):
        s.sendall(requests[i % len(requests)])
        status, _ = read_response(s)
        ok += status == 200
    s.close()
    return ok


def gone(s, reset):
    if reset:
        s.setsockopt(socket.SOL_SOCKET, socket.SO_LINGER, struct.pack("ii", 1, 0))
    s.close()


def main():
    port, n = int(sys.argv[1]), int(sys.argv[2])
    results = {}
    results["text_json"] = keepalive(port, [b"GET /text HTTP/1.1\r\nhost: x\r\n\r\n",
                                            b"GET /json HTTP/1.1\r\nhost: x\r\n\r\n"], n)
    results["echo"] = keepalive(port, [
        b"POST /echo HTTP/1.1\r\nhost: x\r\ncontent-length: 11\r\n\r\nhello world",
        b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: chunked\r\n\r\n5\r\nhello\r\n6\r\n world\r\n0\r\n\r\n",
        b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 40000\r\n\r\n" + b"e" * 40000,
    ], n // 2)
    results["sleep"] = keepalive(port, [b"GET /sleep?ms=1 HTTP/1.1\r\nhost: x\r\n\r\n"], n // 2)
    results["stream"] = keepalive(port, [b"GET /stream?n=8&kb=4 HTTP/1.1\r\nhost: x\r\n\r\n"], n // 4)
    results["parts"] = keepalive(port, [b"GET /fiberparts?n=30 HTTP/1.1\r\nhost: x\r\n\r\n",
                                        b"GET /fiberparts?n=100 HTTP/1.1\r\nhost: x\r\n\r\n"], n // 10)
    k = max(n // 20, 5)
    for i in range(k):  # mid-request
        s = connect(port)
        s.sendall(b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 1000\r\n\r\n" + b"q" * 300)
        gone(s, i % 2 == 1)
    socks = []
    for i in range(k):  # mid-suspension
        s = connect(port)
        s.sendall(b"GET /sleep?ms=500 HTTP/1.1\r\nhost: x\r\n\r\n")
        socks.append(s)
    time.sleep(0.3)
    for i, s in enumerate(socks):
        gone(s, i % 2 == 1)
    for i in range(k):  # mid-stream
        s = connect(port)
        s.sendall(b"GET /stream?n=400&kb=64 HTTP/1.1\r\nhost: x\r\n\r\n")
        s.recv(32768)
        gone(s, i % 2 == 1)
    results["disconnects"] = 3 * k
    bad = 0
    for raw in (b"GET / HTTP/1.1\r\nx-a: \x01\r\n\r\n", b"\x00\x01garbage\r\n\r\n",
                b"POST /size HTTP/1.1\r\ncontent-length: 5\r\ntransfer-encoding: chunked\r\n\r\n",
                b"POST /size HTTP/1.1\r\ntransfer-encoding: chunked\r\n\r\nzz\r\n\r\n"):
        for _ in range(max(n // 40, 3)):
            s = connect(port)
            s.sendall(raw)
            data = s.recv(4096)
            bad += data.startswith(b"HTTP/1.1 4") or data.startswith(b"HTTP/1.1 5")
            s.close()
    results["invalid"] = bad
    time.sleep(1.0)
    expected_ok = results["text_json"] == n and results["sleep"] == n // 2 and results["stream"] == n // 4
    print("drive " + " ".join(f"{k}={v}" for k, v in results.items()))
    print(f"{'PASS' if expected_ok else 'FAIL'} drive requests~{sum(results.values())}")
    return 0 if expected_ok else 1


if __name__ == "__main__":
    sys.exit(main())
