"""500 concurrent connections: echo on each, then one broadcast reaching all."""
import os
import sys

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403
import json  # noqa: E402

COUNT = 500


def test(host, port):
    clients = [Client(host, port) for _ in range(COUNT)]
    ids = [c.expect_event("welcome")["id"] for c in clients]
    check(len(set(ids)) == COUNT, "unique ids")
    for index, c in enumerate(clients):
        c.send_event("echo", index)
    for index, c in enumerate(clients):
        check(c.expect_event("echo") == index, "echo %d" % index)
    clients[0].send_event("all", "everyone")
    for c in clients:
        check(c.expect_event("all") == "everyone", "broadcast")
    for c in clients:
        c.close()
    for c in clients:
        c.expect_close()
        c.shutdown()
    # the server still accepts after the wave
    last = Client(host, port)
    last.expect_event("welcome")
    json.dumps(ids)


main(test)
