"""Two requests with their own buffer and an async wait run at once on one
worker; each must get back only its own output."""

import sys
import threading
import time
import urllib.request

host, port = sys.argv[1], sys.argv[2]
results: dict[str, str] = {}


def fetch(request_id: str, ms: int) -> None:
    url = f"http://{host}:{port}/isolated?id={request_id}&ms={ms}"
    with urllib.request.urlopen(url, timeout=10) as response:
        results[request_id] = response.read().decode()


started = time.monotonic()
threads = [threading.Thread(target=fetch, args=(rid, 300)) for rid in ("A", "B")]
for thread in threads:
    thread.start()
for thread in threads:
    thread.join()
elapsed = time.monotonic() - started

expected = {"A": "A:[A-start;A-end]", "B": "B:[B-start;B-end]"}
if results != expected:
    sys.exit(f"bodies {results!r} != {expected!r}")
# Both waits overlapped on the single worker (otherwise the case proves nothing).
if elapsed >= 0.55:
    sys.exit(f"requests did not overlap: {elapsed:.2f}s for two 0.3s waits")
