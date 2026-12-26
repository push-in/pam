"""register_shutdown_function() of requests that run at the same time, and
the worker's memory over many requests (ADR 0050, push-in/pam-team#1242)."""

import json
import sys
import threading
import time
import urllib.request

host, port = sys.argv[1], sys.argv[2]


def get(path: str) -> dict:
    with urllib.request.urlopen(f"http://{host}:{port}{path}", timeout=10) as response:
        return json.loads(response.read().decode())


def expect(label: str, actual, wanted) -> None:
    if actual != wanted:
        sys.exit(f"{label}: {actual!r} != {wanted!r}")


results: dict[str, dict] = {}


def run(path: str, key: str) -> threading.Thread:
    thread = threading.Thread(target=lambda: results.__setitem__(key, get(path)))
    thread.start()
    return thread


# Each function belongs to the request that registered it, even while both are
# suspended: the one that ends first runs only its own.
slow = run("/register-wait?id=slow&ms=900", "slow")
time.sleep(0.2)
fast = run("/register-wait?id=fast&ms=100", "fast")
fast.join()
expect("fast response", results["fast"], {"ran": False})
expect("fast ran", get("/ran?id=fast"), {"ran": True})
expect("slow not yet", get("/ran?id=slow"), {"ran": False})
slow.join()
expect("slow response", results["slow"], {"ran": False})
expect("slow ran", get("/ran?id=slow"), {"ran": True})

# 1,000 requests that each register a function holding 64 KiB: the list does
# not grow, so neither does the worker's memory (it grew by 64 MiB before).
for index in range(50):
    get(f"/register?id=warm-{index % 4}")
before = get("/state")["memory"]
for index in range(1000):
    get(f"/register?id=loop-{index % 4}")
after = get("/state")
expect("boot function still waits for the worker", after["boot_ran"], False)
grown = after["memory"] - before
if grown > 1024 * 1024:
    sys.exit(f"memory grew by {grown} bytes over 1,000 requests")
print(f"concurrent: ok (memory {grown:+d} bytes over 1,000 requests)")
