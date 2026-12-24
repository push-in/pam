"""A NATS stand-in for the ws-nats case: the client protocol
Pam\\WS\\NatsAdapter speaks (CONNECT, SUB, PUB, PING/PONG, MSG).

usage: nats_stub.py <case dir> [port]

CONNECT must carry auth_token "secret", or the stub answers -ERR and closes.
Every PUB is delivered as MSG to each subscription of its subject, the
publisher's included (NATS echoes by default). It writes its port to
<case dir>/nats.port, its pid to nats.pid and, on every change, nats.json:
{"accepted": connections so far, "subscribed": connections subscribed now}.
It exits once the case directory is gone or after five minutes.
"""
import json
import os
import socket
import sys
import threading
import time

TOKEN = "secret"
directory = sys.argv[1]
lock = threading.Lock()
subscriptions = {}  # connection -> {sid: subject}
accepted = [0]


def write(name, value):
    path = os.path.join(directory, name)
    with open(path + ".tmp", "w") as handle:
        handle.write(value)
    os.replace(path + ".tmp", path)


def publish_state():
    with lock:
        state = {"accepted": accepted[0], "subscribed": sum(1 for subs in subscriptions.values() if subs)}
        write("nats.json", json.dumps(state))


def deliver(subject, payload):
    with lock:
        targets = [(c, sid) for c, subs in subscriptions.items() for sid, s in subs.items() if s == subject]
    for connection, sid in targets:
        try:
            connection.sendall(b"MSG %s %s %d\r\n%s\r\n" % (subject, sid, len(payload), payload))
        except OSError:
            pass


def serve(connection):
    with lock:
        accepted[0] += 1
        subscriptions[connection] = {}
    publish_state()
    buffer = b""
    authorized = False
    try:
        connection.sendall(b'INFO {"server_id":"stub","auth_required":true,"max_payload":1048576}\r\n')
        while True:
            end = buffer.find(b"\r\n")
            line = buffer[:end] if end >= 0 else b""
            verb = line.split(b" ", 1)[0].upper()
            length = int(line.split(b" ")[-1]) if verb == b"PUB" else 0
            if end < 0 or (verb == b"PUB" and len(buffer) < end + 2 + length + 2):
                chunk = connection.recv(65536)
                if not chunk:
                    return
                buffer += chunk
                continue
            buffer = buffer[end + 2:]
            if verb == b"CONNECT":
                authorized = json.loads(line[len(b"CONNECT "):]).get("auth_token") == TOKEN
            if not authorized:
                connection.sendall(b"-ERR 'Authorization Violation'\r\n")
                return
            if verb == b"SUB":
                _, subject, sid = line.split(b" ")
                with lock:
                    subscriptions[connection][sid] = subject
                publish_state()
            elif verb == b"PUB":
                payload, buffer = buffer[:length], buffer[length + 2:]
                deliver(line.split(b" ")[1], payload)
            elif verb == b"PING":
                connection.sendall(b"PONG\r\n")
    except OSError:
        pass
    finally:
        with lock:
            subscriptions.pop(connection, None)
        publish_state()
        connection.close()


def main():
    listener = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    listener.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    listener.bind(("127.0.0.1", int(sys.argv[2]) if len(sys.argv) > 2 else 0))
    listener.listen(64)
    listener.settimeout(1)
    write("nats.pid", str(os.getpid()))
    write("nats.port", str(listener.getsockname()[1]))
    deadline = time.monotonic() + 300
    while time.monotonic() < deadline and os.path.isdir(directory):
        try:
            connection, _ = listener.accept()
        except socket.timeout:
            continue
        threading.Thread(target=serve, args=(connection,), daemon=True).start()


main()
