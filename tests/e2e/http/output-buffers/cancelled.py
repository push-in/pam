"""A client that disconnects while its request waits with a buffer open: the
cancelled request's buffers never reach the next request on the worker."""

import socket
import sys
import time
import urllib.request

host, port = sys.argv[1], int(sys.argv[2])

for _ in range(3):
    with socket.create_connection((host, port), timeout=5) as client:
        client.sendall(b"GET /isolated?id=gone&ms=400 HTTP/1.1\r\nHost: x\r\n\r\n")
        time.sleep(0.1)
time.sleep(0.6)

for path, expected in (("/level", "level=1"), ("/wait?ms=10", "level-before=1 after=2 got='pre-wait;'")):
    with urllib.request.urlopen(f"http://{host}:{port}{path}", timeout=10) as response:
        body = response.read().decode()
    if body != expected:
        sys.exit(f"{path}: {body!r} != {expected!r}")
