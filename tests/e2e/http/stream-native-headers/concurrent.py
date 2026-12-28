"""headers_sent() of requests that run while a streamed one is suspended.

The streamed request marks its headers sent with its first chunk and keeps
them so while it waits; the requests that run meanwhile start with
headers_sent() false (push-in/pam-team#1447).
"""

import sys
import threading
import time
import urllib.request

host, port = sys.argv[1], sys.argv[2]


def get(path: str) -> tuple[str, str | None]:
    with urllib.request.urlopen(f"http://{host}:{port}{path}", timeout=10) as response:
        return response.read().decode(), response.headers.get("X-Late")


def expect(label: str, actual: object, wanted: object) -> None:
    if actual != wanted:
        sys.exit(f"{label}: {actual!r} != {wanted!r}")


results: dict[str, tuple[str, str | None]] = {}


def run() -> None:
    results["stream"] = get("/in-producer-wait?ms=800")


stream = threading.Thread(target=run)
stream.start()
time.sleep(0.3)
for index in range(20):
    expect(f"during the stream {index}", get("/headers-sent"), ("headers sent: false", None))
stream.join()
expect("the stream", results["stream"], ("first\nresumed: true\n", None))
expect("after the stream", get("/headers-sent"), ("headers sent: false", None))
