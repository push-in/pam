"""Line echo backend for http/cluster-boot-connection: numbers its connections,
answers `conn<N>:<line>` and records the count in backend.count. Prints its
port, then exits when the PAM process that started it ends (it is reparented)
or after 120 s. Not on stdin EOF: the pipes the application opened at boot are
closed before the workers fork."""
import os
import socket
import threading
import time

server = socket.socket()
server.bind(("127.0.0.1", 0))
server.listen(64)
print(server.getsockname()[1], flush=True)
accepted = [0]
lock = threading.Lock()


def serve(connection, number):
    with connection, connection.makefile("rwb", buffering=0) as stream:
        for line in stream:
            stream.write(b"conn%d:%s" % (number, line))


def accept():
    while True:
        connection, _ = server.accept()
        with lock:
            accepted[0] += 1
            number = accepted[0]
            with open("backend.count", "w") as count:
                count.write("%d\n" % number)
        threading.Thread(target=serve, args=(connection, number), daemon=True).start()


threading.Thread(target=accept, daemon=True).start()
parent = os.getppid()
deadline = time.monotonic() + 120
while time.monotonic() < deadline and os.getppid() == parent:
    time.sleep(0.1)
os._exit(0)
