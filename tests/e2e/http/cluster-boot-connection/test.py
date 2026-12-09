"""PAM_WORKERS=2: a connection the application opened at boot is not shared.

The supervisor disconnects it before forking, so each worker reconnects on its
first use and 32 parallel requests never read each other's replies; the
Pam\\Fork forked hooks ran in each worker and the WebSocket node ids differ.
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
    states = {}
    for _ in range(40):
        state = get(host, port, "/state")
        states[state["pid"]] = state
        if len(states) == 2:
            break
    check(len(states) == 2, "requests reached one worker only: %r" % states)
    for state in states.values():
        check(state["forkHookRan"], "pam_on_fork did not run in worker %s" % state["pid"])
    nodes = {state["node"] for state in states.values()}
    check(len(nodes) == 2 and "" not in nodes, "WebSocket node ids %r" % nodes)

    replies = []

    def ask():
        replies.append(get(host, port, "/ask"))

    threads = [threading.Thread(target=ask) for _ in range(32)]
    for thread in threads:
        thread.start()
    for thread in threads:
        thread.join(30)
    check(len(replies) == 32, "%d of 32 parallel requests answered" % len(replies))
    connections = {}
    for reply in replies:
        connection, _, echoed = reply["reply"].partition(":")
        check(echoed == str(reply["pid"]), "worker %s read the reply %r" % (reply["pid"], reply["reply"]))
        connections.setdefault(reply["pid"], set()).add(connection)
    for pid, used in connections.items():
        check("conn1" not in used, "worker %s used the boot connection: %r" % (pid, connections))
    used = list(connections.values())
    check(len(used) < 2 or used[0].isdisjoint(used[1]), "the workers share a connection: %r" % connections)


main(test)
