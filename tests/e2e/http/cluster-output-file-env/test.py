"""PAM_WORKERS=2: workers writing to a server output file opened without O_APPEND lose no line.

Every request writes one line through STDERR, STDOUT and a php://stderr handle
opened at boot. Requests go to at least two workers; afterwards server.log must
hold each of those lines exactly once (a worker with a private offset on the
output writes over the lines of the master and of its siblings).
"""
import http.client
import os
import re
import sys
import threading

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import check, main  # noqa: E402

REQUESTS = 240
THREADS = 8


def get(host, port, path):
    connection = http.client.HTTPConnection(host, port, timeout=10)
    try:
        connection.request("GET", path, headers={"Connection": "close"})
        response = connection.getresponse()
        body = response.read().decode()
        check(response.status == 200, "GET %s: %d %r" % (path, response.status, body))
        return body
    finally:
        connection.close()


def test(host, port):
    pids = set()
    errors = []
    lock = threading.Lock()

    def fire(start):
        for n in range(start, REQUESTS, THREADS):
            try:
                pid = get(host, port, "/line?n=%d" % n)
            except Exception as error:  # noqa: BLE001 - reported below
                with lock:
                    errors.append("%d: %s" % (n, error))
                continue
            with lock:
                pids.add(pid)

    threads = [threading.Thread(target=fire, args=(start,)) for start in range(THREADS)]
    for thread in threads:
        thread.start()
    for thread in threads:
        thread.join(60)
    check(not errors, "%d requests failed: %s" % (len(errors), errors[:3]))
    check(len(pids) >= 2, "all requests reached one worker (%r); the test needs two writers" % pids)

    with open("server.log", "rb") as log:
        text = log.read().decode("utf-8", "replace")
    for channel in ("stderr", "stdout", "boot"):
        seen = [int(n) for n in re.findall(r"^e2e-%s (\d+) \d+$" % channel, text, re.M)]
        missing = sorted(set(range(REQUESTS)) - set(seen))
        check(not missing and len(seen) == REQUESTS,
              "%s: %d of %d lines in server.log, missing %r" % (channel, len(set(seen)), REQUESTS, missing[:10]))


main(test)
