"""A Redis stand-in for the ws-redis-streams case: the commands
Pam\\WS\\RedisStreamsAdapter sends through Pam\\Redis\\Client, over RESP2.

usage: redis_stub.py <case dir> [port]

AUTH (password "secret"), PING, SELECT, XADD key MAXLEN ~ n * field value...,
XREAD COUNT n STREAMS key id and XREVRANGE key + - COUNT n. It writes its port
to <case dir>/redis.port and its pid to redis.pid, and exits once the case
directory is gone or after five minutes.
"""
import os
import socket
import sys
import threading
import time

PASSWORD = b"secret"
directory = sys.argv[1]
streams = {}
lock = threading.Lock()
last_id = [0, 0]


def bulk(value):
    return b"$%d\r\n%s\r\n" % (len(value), value)


def array(items):
    return b"*%d\r\n" % len(items) + b"".join(items)


def entry(item):
    identifier, fields = item
    return array([bulk(identifier), array([bulk(value) for value in fields])])


def parse_id(text):
    milliseconds, _, sequence = text.partition(b"-")
    return int(milliseconds), int(sequence or b"0")


def next_id():
    now = int(time.time() * 1000)
    last_id[:] = [now, 0] if now > last_id[0] else [last_id[0], last_id[1] + 1]
    return b"%d-%d" % tuple(last_id)


def execute(command, state):
    name = command[0].upper()
    if name == b"AUTH":
        state["auth"] = command[-1] == PASSWORD
        return b"+OK\r\n" if state["auth"] else b"-WRONGPASS invalid username-password pair\r\n"
    if not state["auth"]:
        return b"-NOAUTH Authentication required.\r\n"
    if name == b"PING":
        return b"+PONG\r\n"
    if name == b"SELECT":
        return b"+OK\r\n"
    with lock:
        if name == b"XADD":
            key, rest = command[1], command[2:]
            limit = None
            if rest[0].upper() == b"MAXLEN":
                limit, rest = int(rest[2] if rest[1] == b"~" else rest[1]), rest[3 if rest[1] == b"~" else 2:]
            assert rest[0] == b"*", rest
            identifier = next_id()
            items = streams.setdefault(key, [])
            items.append((identifier, rest[1:]))
            if limit is not None:
                del items[:max(0, len(items) - limit)]
            return bulk(identifier)
        if name == b"XREAD":
            assert command[1].upper() == b"COUNT" and command[3].upper() == b"STREAMS", command
            count, key, after = int(command[2]), command[4], command[5]
            items = [] if after == b"$" else [
                item for item in streams.get(key, []) if parse_id(item[0]) > parse_id(after)
            ][:count]
            return array([array([bulk(key), array([entry(item) for item in items])])]) if items else b"*-1\r\n"
        if name == b"XREVRANGE":
            count = int(command[5]) if len(command) > 5 else 10
            return array([entry(item) for item in reversed(streams.get(command[1], [])[-count:])])
    return b"-ERR unknown command '%s'\r\n" % name


def serve(connection):
    state = {"auth": False}
    buffer = b""
    with connection:
        while True:
            while True:
                command = read_command(buffer)
                if command is None:
                    break
                buffer = command[1]
                connection.sendall(execute(command[0], state))
            chunk = connection.recv(65536)
            if not chunk:
                return
            buffer += chunk


def read_command(buffer):
    if not buffer.startswith(b"*"):
        return None
    end = buffer.find(b"\r\n")
    if end < 0:
        return None
    count, position, parts = int(buffer[1:end]), end + 2, []
    for _ in range(count):
        end = buffer.find(b"\r\n", position)
        if end < 0:
            return None
        length = int(buffer[position + 1:end])
        start = end + 2
        if len(buffer) < start + length + 2:
            return None
        parts.append(buffer[start:start + length])
        position = start + length + 2
    return parts, buffer[position:]


def main():
    listener = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    listener.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    listener.bind(("127.0.0.1", int(sys.argv[2]) if len(sys.argv) > 2 else 0))
    listener.listen(64)
    listener.settimeout(1)
    for name, value in (("redis.pid", os.getpid()), ("redis.port", listener.getsockname()[1])):
        with open(os.path.join(directory, name + ".tmp"), "w") as handle:
            handle.write(str(value))
        os.replace(os.path.join(directory, name + ".tmp"), os.path.join(directory, name))
    deadline = time.monotonic() + 300
    while time.monotonic() < deadline and os.path.isdir(directory):
        try:
            connection, _ = listener.accept()
        except socket.timeout:
            continue
        threading.Thread(target=serve, args=(connection,), daemon=True).start()


main()
