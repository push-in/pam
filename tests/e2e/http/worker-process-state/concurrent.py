"""Process state of requests that run at the same time on one worker.

The state belongs to the process: a change applies to every request while
the request that made it runs, and is undone when the last running request
that changed it ends (docs/async-runtime.md, "What persists between requests").
"""

import json
import sys
import threading
import time
import urllib.request

host, port = sys.argv[1], sys.argv[2]


def get(path: str) -> dict:
    with urllib.request.urlopen(f"http://{host}:{port}{path}", timeout=10) as response:
        return json.loads(response.read().decode())


def expect(label: str, actual: dict, boot: bool) -> None:
    wanted = {"boot": boot, "handler": boot}
    if actual != wanted:
        sys.exit(f"{label}: {actual!r} != {wanted!r}")


results: dict[str, dict] = {}


def run(path: str, key: str) -> threading.Thread:
    thread = threading.Thread(target=lambda: results.__setitem__(key, get(path)))
    thread.start()
    return thread


# A request suspended after changing the state: a request that ends in the
# meantime does not undo it, and the state is back once the first one ends.
slow = run("/set-wait?ms=800", "slow")
time.sleep(0.3)
expect("during", get("/show"), False)
slow.join()
expect("slow", results["slow"], False)
expect("after", get("/show"), True)

# Two requests change it: the one that ends first leaves it to the other.
first = run("/set-wait?ms=400", "first")
time.sleep(0.1)
second = run("/set-wait?ms=900", "second")
first.join()
expect("between", get("/show"), False)
second.join()
expect("after both", get("/show"), True)
print("concurrent: ok")
