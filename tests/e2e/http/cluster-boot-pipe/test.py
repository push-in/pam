"""PAM_WORKERS=2: a pipe the application opened at boot is not shared.

The supervisor closes it before forking, so 64 parallel requests through the
boot helper read EOF in both workers, and none reads another request's token.
"""
import http.client
import json
import os
import sys
import threading

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import check, main  # noqa: E402


def get(host, port, path):
    connection = http.client.HTTPConnection(host, port, timeout=10)
    try:
        connection.request("GET", path, headers={"Connection": "close"})
        response = connection.getresponse()
        body = response.read()
        check(response.status == 200, "GET %s: %d %r" % (path, response.status, body))
        return json.loads(body)
    finally:
        connection.close()


def test(host, port):
    replies = []

    def ask():
        replies.append(get(host, port, "/ask"))

    threads = [threading.Thread(target=ask) for _ in range(64)]
    for thread in threads:
        thread.start()
    for thread in threads:
        thread.join(30)
    check(len(replies) == 64, "%d of 64 parallel requests answered" % len(replies))
    pids = {reply["pid"] for reply in replies}
    check(len(pids) == 2, "requests reached %d worker(s)" % len(pids))
    for reply in replies:
        check(reply["got"] is None, "worker %s read %r through the boot pipe (sent %r)"
              % (reply["pid"], reply["got"], reply["sent"]))


main(test)
