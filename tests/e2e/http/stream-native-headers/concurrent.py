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

# Nor does its session reach them: a request without a cookie that runs while
# a streamed one with a session is suspended starts with no session id.
login: dict[str, str] = {}


def run_login() -> None:
    with urllib.request.urlopen(f"http://{host}:{port}/login-stream-wait?ms=800", timeout=10) as response:
        login["body"] = response.read().decode()


stream = threading.Thread(target=run_login)
stream.start()
time.sleep(0.3)
for index in range(20):
    expect(f"whoami during the stream {index}", get("/whoami"), ("before '', user none", None))
stream.join()
expect("the login stream", login.get("body"), "first\nuser bob\n")
expect("whoami after the stream", get("/whoami"), ("before '', user none", None))
