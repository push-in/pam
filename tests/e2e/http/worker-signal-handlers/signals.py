"""pcntl_signal() of a request is undone when it ends (push-in/pam-team#1242):
the PHP handlers and the worker's signal dispositions are the boot ones again."""

import json
import sys
import urllib.request

host, port = sys.argv[1], sys.argv[2]


def get(path: str) -> dict:
    with urllib.request.urlopen(f"http://{host}:{port}{path}", timeout=10) as response:
        return json.loads(response.read().decode())


boot = get("/show")
if not boot["pcntl"] or boot["masks"] is None:
    print("signals: skipped (needs pcntl and /proc)")
    sys.exit(0)
wanted = {"pcntl": True, "masks": boot["masks"], "term": True, "usr1": True, "usr2": True}
if boot != wanted:
    sys.exit(f"boot: {boot!r}")
changed = get("/set")
if changed["masks"] == boot["masks"] or changed["term"] or changed["usr1"] or changed["usr2"]:
    sys.exit(f"the set changed nothing: {changed!r}")
after = get("/show")
if after != wanted:
    sys.exit(f"next request: {after!r} != {wanted!r}")
print("signals: ok")
