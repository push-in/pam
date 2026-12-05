"""maxConcurrentRequests=1: a WebSocket event waits for the slot of a suspended request."""
import json
import os
import socket
import sys
import threading
import time

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403


def http_get(host, port, path, out):
    stream = socket.create_connection((host, port), timeout=10)
    try:
        stream.sendall(("GET %s HTTP/1.1\r\nHost: %s\r\nConnection: close\r\n\r\n" % (path, host)).encode())
        chunks = []
        while True:
            data = stream.recv(65536)
            if not data:
                break
            chunks.append(data)
    finally:
        stream.close()
    raw = b"".join(chunks).decode("latin-1")
    out[path] = (raw.split("\r\n", 1)[0], raw.split("\r\n\r\n", 1)[-1], time.monotonic())


def test(host, port):
    client = Client(host, port)
    client.expect_event("welcome")
    results = {}
    hold = threading.Thread(target=http_get, args=(host, port, "/hold", results))
    hold.start()
    time.sleep(0.15)  # /hold is suspended in delay(0.4) and holds the only slot
    client.send_event("mark")
    time.sleep(0.05)  # the event is queued before the probe
    probe = threading.Thread(target=http_get, args=(host, port, "/probe", results))
    probe.start()
    marked = client.expect_event("marked")
    hold.join(10)
    probe.join(10)
    check(marked["during"] is False, "the WebSocket event ran inside the suspended request: %r" % marked)
    check(marked["releasedAt"] > 0 and marked["at"] >= marked["releasedAt"], "event before the slot was released: %r" % marked)
    status, body, _ = results["/hold"]
    check(status == "HTTP/1.1 200 OK" and json.loads(body)["marks"] == 0, "/hold: %s %s" % (status, body))
    status, body, _ = results["/probe"]
    check(status == "HTTP/1.1 200 OK", "/probe: %s" % status)
    probed = json.loads(body)
    check(probed == {"marks": 1, "holding": False}, "/probe did not run after the queued event (FIFO): %r" % probed)
    client.close()
    client.expect_close()
    client.shutdown()


main(test)
