"""A hand-off the receiving worker cannot install does not keep its room
(`pam start --workers 2`, maxConnections 8).

With its descriptor limit reached, the receiver's recvmsg() drops the socket
(EMFILE: MSG_CTRUNC and no descriptor). The sender had reserved a place in
the receiver's room for it; the receiver gives that place back. Once its
limit is raised again it takes connections as before, instead of staying
full with hand-offs that never landed.
"""
import os
import resource
import socket
import sys
import time

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import *  # noqa: E402,F403

LIMITED = 40
AFTER = 20


def pid_of(s):
    s.sendall(b"GET /pid HTTP/1.1\r\nHost: x\r\n\r\n")
    data = b""
    while b"}" not in data.partition(b"\r\n\r\n")[2]:
        chunk = s.recv(4096)
        if not chunk:
            return None
        data += chunk
    return int(data.split(b'"pid":')[1].split(b"}")[0])


def test(host, port):
    workers = set()
    for _ in range(100):
        with socket.create_connection((host, port), timeout=5) as s:
            workers.add(pid_of(s))
        if len(workers) == 2:
            break
    check(len(workers) == 2 and None not in workers, "workers seen: %r" % workers)
    receiver, sender = sorted(workers)
    soft, hard = resource.prlimit(receiver, resource.RLIMIT_NOFILE)
    resource.prlimit(receiver, resource.RLIMIT_NOFILE, (len(os.listdir("/proc/%d/fd" % receiver)), hard))
    # the sender keeps these open, so it hands the next ones to the receiver
    held, dropped = [], 0
    try:
        for _ in range(LIMITED):
            s = socket.create_connection((host, port), timeout=1)
            held.append(s)
            try:
                if pid_of(s) is None:
                    dropped += 1
            except (socket.timeout, ConnectionResetError):
                dropped += 1
    finally:
        resource.prlimit(receiver, resource.RLIMIT_NOFILE, (soft, hard))
    for s in held:
        s.close()
    check(dropped >= 9, "only %d connections were lost to the receiver's descriptor limit" % dropped)
    time.sleep(1.0)  # both workers notice the closes and publish their counts

    served = {}
    for _ in range(AFTER):
        with socket.create_connection((host, port), timeout=1) as s:
            try:
                pid = pid_of(s)
            except (socket.timeout, ConnectionResetError):
                pid = "unanswered"
            served[pid] = served.get(pid, 0) + 1
    check(served.get(receiver, 0) > 0 and "unanswered" not in served,
          "after its limit came back the receiver answered %d of %d connections: %r (receiver %d, sender %d)"
          % (served.get(receiver, 0), AFTER, served, receiver, sender))


main(test)
