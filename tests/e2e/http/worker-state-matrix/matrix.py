"""Process state one request changes, read by the next request (push-in/pam-team#1233).

For every probe of probes.php: read it (boot), change it in request A, read it
again in request B. B reads the boot value under a SAPI that runs one PHP
request per HTTP request (`php -S`, PHP-FPM); a worker that keeps the process
between requests may still show A's value.

    matrix.py HOST PORT           # pam start: compare with each probe's `expect`
    matrix.py HOST PORT --oracle  # php -S: every probe but the `process` ones reads its boot value
    matrix.py HOST PORT --report  # print the outcomes only, never fail

The probes run in a fixed order on one worker (`--workers 1`), each against
the state the probes before it left.
"""

import http.server
import json
import sys
import threading
import urllib.error
import urllib.request

host, port, *flags = sys.argv[1:]
mode = flags[0] if flags else "--expect"
if mode not in ("--expect", "--oracle", "--report"):
    sys.exit(f"unknown option {mode}")


class Upstream(http.server.BaseHTTPRequestHandler):
    """The HTTP server a probe calls out to (an outgoing request's response headers)."""

    def do_GET(self) -> None:
        self.send_response(200)
        self.send_header("X-Upstream-Probe", "request-a")
        self.send_header("Content-Length", "8")
        self.end_headers()
        self.wfile.write(b"upstream")

    def log_message(self, format: str, *args: object) -> None:
        pass


# Its own port: with one worker, a probe that called the server under test would wait for itself.
upstream = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Upstream)
threading.Thread(target=upstream.serve_forever, daemon=True).start()
upstream_port = upstream.server_address[1]


def call(path: str) -> str:
    """Value a probe endpoint returned; a response that carries a probe's header leaks it."""
    try:
        with urllib.request.urlopen(f"http://{host}:{port}{path}?upstream={upstream_port}", timeout=10) as response:
            body = response.read().decode()
            stray = [f"{name}: {value}" for name, value in response.getheaders() if name.lower().startswith("x-matrix")]
    except urllib.error.HTTPError as error:
        raise SystemExit(f"{path}: HTTP {error.code} {error.read().decode()[:300]}")
    try:
        value = json.loads(body)["value"]
    except (ValueError, KeyError, TypeError):
        return f"unreadable body {body[:80]!r}"
    if stray and not path.startswith("/set/"):
        return f"{value} + response header {'; '.join(stray)}"
    return value


with urllib.request.urlopen(f"http://{host}:{port}/probes", timeout=10) as response:
    probes: dict[str, str] = json.loads(response.read().decode())

failures = []
rows = []
for name, expect in probes.items():
    if expect.startswith("skip"):
        print(f"{name}: {expect}")
        continue
    boot = call(f"/get/{name}")
    changed = call(f"/set/{name}")
    after = call(f"/get/{name}")
    outcome = "clean" if after == boot else "leak"
    if changed == boot:
        failures.append(f"{name}: the set did not change the value ({boot!r}), the probe proves nothing")
    if mode == "--oracle":
        wanted = "leak" if expect == "process" else "clean"
    else:
        wanted = "clean" if expect == "clean" else "leak"
    if outcome != wanted:
        if wanted == "clean":
            failures.append(f"{name}: request B read {after!r}, set by request A (boot {boot!r})")
        else:
            failures.append(f"{name}: expected {expect}, but request B read the boot value {after!r}; update `expect`")
    rows.append((name, expect, boot, changed, after, outcome))

width = max(len(row[0]) for row in rows)
for name, expect, boot, changed, after, outcome in rows:
    print(f"{name:<{width}}  {outcome:<5}  expect={expect:<12} boot={boot!r} set={changed!r} next={after!r}")

if failures and mode != "--report":
    sys.exit("\n".join(failures))
