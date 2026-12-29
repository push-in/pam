"""A request suspended after a flush() keeps its session to itself.

Requests without a cookie that run while it waits start with no session id,
and see headers_sent() false (push-in/pam-team#1466).
"""

import sys
import threading
import time
import urllib.request

host, port = sys.argv[1], sys.argv[2]


def get(path: str) -> str:
    with urllib.request.urlopen(f"http://{host}:{port}{path}", timeout=10) as response:
        return response.read().decode()


def expect(label: str, actual: object, wanted: object) -> None:
    if actual != wanted:
        sys.exit(f"{label}: {actual!r} != {wanted!r}")


login: dict[str, str] = {}


def run_login() -> None:
    login["body"] = get("/login-flush-wait?ms=800")


stream = threading.Thread(target=run_login)
stream.start()
time.sleep(0.3)
for index in range(10):
    expect(f"whoami during the stream {index}", get("/whoami"), "before '', user none")
    expect(f"headers during the stream {index}", get("/headers-sent"), "headers sent: false")
stream.join()
expect("the login stream", login.get("body"), "first\nuser bob\n")
expect("whoami after the stream", get("/whoami"), "before '', user none")
