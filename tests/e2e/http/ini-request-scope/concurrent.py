"""INI changes of requests that run at the same time on one worker.

The engine's settings belong to the process: the time limit a request sets
applies to every request while it runs, and is undone when the last running
request that set it ends (docs/async-runtime.md).
"""

import json
import socket
import sys
import threading
import time
import urllib.request

host, port = sys.argv[1], sys.argv[2]


def get(path: str) -> dict:
    with urllib.request.urlopen(f"http://{host}:{port}{path}", timeout=10) as response:
        return json.loads(response.read().decode())


def start(path: str, results: dict, key: str) -> threading.Thread:
    def run() -> None:
        results[key] = get(path)

    thread = threading.Thread(target=run)
    thread.start()
    return thread


def expect(label: str, actual: dict, limit: str, boot: bool) -> None:
    wanted = {"boot": boot, "limit": limit, "precision": "12"}
    if actual != wanted:
        sys.exit(f"{label}: {actual!r} != {wanted!r}")


results: dict[str, dict] = {}

# 1. A request suspended after set_time_limit(): another request sees the
#    limit while it runs, and nobody does after it ends.
a = start("/limit-wait?seconds=40&ms=800", results, "a")
time.sleep(0.3)
expect("during A", get("/show"), "40", False)
a.join()
expect("A itself", results["a"], "40", False)
expect("after A", get("/show"), "0", True)

# 2. Two running requests set a limit: the first one to end does not undo
#    the other's; the last one restores it.
b = start("/limit-wait?seconds=50&ms=600", results, "b")
time.sleep(0.15)
c = start("/limit-wait?seconds=60&ms=1200", results, "c")
b.join()
expect("B (its limit was replaced by C's)", results["b"], "60", False)
expect("after B, while C runs", get("/show"), "60", False)
c.join()
expect("C itself", results["c"], "60", False)
expect("after B and C", get("/show"), "0", True)

# 3. A request cancelled by its client's disconnect restores the limit it
#    set, long before its wait would have ended.
sent = time.monotonic()
with socket.create_connection((host, int(port)), timeout=5) as client:
    client.sendall(b"GET /limit-wait?seconds=70&ms=4000 HTTP/1.1\r\nHost: e2e\r\n\r\n")
    time.sleep(0.3)
    expect("during the abandoned request", get("/show"), "70", False)
while (shown := get("/show")) != {"boot": True, "limit": "0", "precision": "12"}:
    if time.monotonic() - sent > 3:
        sys.exit(f"after the disconnect: {shown!r}")
    time.sleep(0.05)

# 4. The zone of date_default_timezone_set() follows the same rule
#    (push-in/pam-team#1219).
boot_zone = get("/state")["timezone"]
d = start("/timezone-wait?ms=800", results, "d")
time.sleep(0.3)
during = get("/state")
if during != {"boot": False, "timezone": "Asia/Tokyo"}:
    sys.exit(f"during D: {during!r}")
d.join()
if results["d"] != {"boot": False, "timezone": "Asia/Tokyo"}:
    sys.exit(f"D itself: {results['d']!r}")
after = get("/state")
if after != {"boot": True, "timezone": boot_zone}:
    sys.exit(f"after D: {after!r}")

# 5. So do mbstring's detect order and the other setters without a directive
#    (push-in/pam-team#1223).
boot_order = get("/mb")["order"]
e = start("/mb-wait?ms=800", results, "e")
time.sleep(0.3)
during = get("/mb")
if during != {"boot": False, "order": "ASCII"}:
    sys.exit(f"during E: {during!r}")
e.join()
if results["e"] != {"boot": False, "order": "ASCII"}:
    sys.exit(f"E itself: {results['e']!r}")
after = get("/mb")
if after != {"boot": True, "order": boot_order}:
    sys.exit(f"after E: {after!r}")
