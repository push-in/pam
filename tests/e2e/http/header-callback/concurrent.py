"""header_register_callback() of requests that run at the same time on one worker.

A suspended request keeps its callback parked: the requests that run
meanwhile neither call nor replace it (push-in/pam-team#1439).
"""

import sys
import threading
import time
import urllib.request

host, port = sys.argv[1], sys.argv[2]


def get(path: str) -> tuple[str, str | None]:
    with urllib.request.urlopen(f"http://{host}:{port}{path}", timeout=10) as response:
        return response.read().decode(), response.headers.get("X-Callback-From")


def start(path: str, results: dict, key: str) -> threading.Thread:
    def run() -> None:
        results[key] = get(path)

    thread = threading.Thread(target=run)
    thread.start()
    return thread


def expect(label: str, actual: object, wanted: object) -> None:
    if actual != wanted:
        sys.exit(f"{label}: {actual!r} != {wanted!r}")


results: dict[str, tuple[str, str | None]] = {}
before = int(get("/runs")[0])

# 1. A registers and waits: a request that runs meanwhile does not run A's callback.
a = start("/register-wait?name=A&ms=800", results, "a")
time.sleep(0.3)
expect("during A", get("/plain"), ("plain", None))
a.join()
expect("A itself", results["a"], ("waited", "A"))

# 2. B registers its own while A waits: each gets its own, once.
a = start("/register-wait?name=A&ms=800", results, "a")
time.sleep(0.15)
b = start("/register-wait?name=B&ms=200", results, "b")
b.join()
expect("B", results["b"], ("waited", "B"))
expect("after B, while A waits", get("/plain"), ("plain", None))
a.join()
expect("A", results["a"], ("waited", "A"))
expect("after A and B", get("/plain"), ("plain", None))
expect("runs of A, B and A", int(get("/runs")[0]) - before, 3)

# 3. Once per request: 1000 requests that register it run it 1000 times, and
#    the request after each has no callback.
before = int(get("/runs")[0])
for index in range(1000):
    expect(f"register {index}", get("/register"), ("register", "register"))
    if index % 100 == 0:
        expect(f"plain after {index}", get("/plain"), ("plain", None))
expect("runs of 1000 requests", int(get("/runs")[0]) - before, 1000)
