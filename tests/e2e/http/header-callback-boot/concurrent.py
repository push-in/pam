"""The boot header callback: once per request, streamed and concurrent (push-in/pam-team#1439)."""

import sys
import threading
import time
import urllib.request

host, port = sys.argv[1], sys.argv[2]


def get(path: str) -> tuple[str, str | None, str | None]:
    with urllib.request.urlopen(f"http://{host}:{port}{path}", timeout=10) as response:
        return (
            response.read().decode(),
            response.headers.get("X-Boot-Callback"),
            response.headers.get("X-Own-Callback"),
        )


def expect(label: str, actual: object, wanted: object) -> None:
    if actual != wanted:
        sys.exit(f"{label}: {actual!r} != {wanted!r}")


# /runs answers the count before its own run, and its header the count after it.
body, header, _ = get("/runs")
expect("/runs header", header, str(int(body) + 1))
runs = int(header)

for index in range(200):
    runs += 1
    expect(f"plain {index}", get("/plain"), ("registered at boot", str(runs), None))
    if index % 50 == 0:
        expect(f"own {index}", get("/own"), ("own", None, "yes"))

# A streamed response that suspends after its first chunk runs it once,
# before that chunk, and not again when it resumes.
runs += 1
expect("stream", get("/stream")[0], f"before: {runs - 1}\nafter: {runs}\n")
runs += 1
expect("after the stream", get("/runs"), (str(runs - 1), str(runs), None))

# A waits without a callback of its own; B registers its own meanwhile, and
# C, after B, gets the boot one. A gets the boot one when it answers.
results: dict[str, tuple[str, str | None, str | None]] = {}
a = threading.Thread(target=lambda: results.setdefault("a", get("/wait?ms=600")))
a.start()
time.sleep(0.2)
expect("B", get("/own"), ("own", None, "yes"))
runs += 1
expect("C", get("/plain"), ("registered at boot", str(runs), None))
a.join()
runs += 1
expect("A", results["a"], ("waited", str(runs), None))
