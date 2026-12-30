# Keep-alive connections that go idle between requests: the transport gives the
# read buffer of an idle connection back and takes one on the next read. Every
# request below must be answered exactly, on the same connection.
import hashlib, json, socket, sys, time

host, port = sys.argv[1], int(sys.argv[2])
IDLE = 0.3  # longer than one loop turn, shorter than the header read timeout


# bytes read past a response, per connection: pipelined responses may arrive
# in one segment
pending = {}


def read_response(s):
    data = pending.pop(s, b"")
    while b"\r\n\r\n" not in data:
        chunk = s.recv(65536)
        if not chunk:
            raise AssertionError("connection closed before a head")
        data += chunk
    head, _, rest = data.partition(b"\r\n\r\n")
    status = head.split(b"\r\n", 1)[0]
    length = next(int(l.split(b":", 1)[1]) for l in head.split(b"\r\n") if l.lower().startswith(b"content-length:"))
    while len(rest) < length:
        chunk = s.recv(65536)
        if not chunk:
            raise AssertionError("connection closed in a body")
        rest += chunk
    if len(rest) > length:
        pending[s] = rest[length:]
    return status, json.loads(rest[:length])


def request(path, body=b"", big=0):
    extra = "X-Big: %s\r\n" % ("h" * big) if big else ""
    return ("POST %s HTTP/1.1\r\nHost: localhost\r\n%sContent-Length: %d\r\n\r\n" % (path, extra, len(body))).encode() + body


def expect(s, path, body=b"", big=0):
    status, answer = read_response(s)
    want = {"path": path, "header": big, "bytes": len(body), "md5": hashlib.md5(body).hexdigest()}
    if status != b"HTTP/1.1 200 OK" or answer != want:
        raise AssertionError("%s: %r %r, expected %r" % (path, status, answer, want))


def done(s):
    if pending.pop(s, b""):
        raise AssertionError("bytes after the last response")
    s.close()


def connect():
    s = socket.create_connection((host, port))
    s.settimeout(5)
    return s


s = connect()
s.sendall(request("/first"))
expect(s, "/first")
time.sleep(IDLE)

# a head that arrives in two reads with the connection idle in between
whole = request("/split", b"abc")
s.sendall(whole[:20])
time.sleep(IDLE)
s.sendall(whole[20:])
expect(s, "/split", b"abc")
time.sleep(IDLE)

# a body and a head larger than the 16 KiB read buffer (it grows), then idle
body = bytes(range(256)) * 160  # 40 KiB
s.sendall(request("/big-body", body))
expect(s, "/big-body", body)
time.sleep(IDLE)
s.sendall(request("/big-head", big=20000))
expect(s, "/big-head", big=20000)
time.sleep(IDLE)

# two requests in one write, then a request cut after its first one
s.sendall(request("/p1", b"1") + request("/p2", b"22"))
expect(s, "/p1", b"1")
expect(s, "/p2", b"22")
second = request("/p4", b"4444")
s.sendall(request("/p3", b"333") + second[:10])
expect(s, "/p3", b"333")
time.sleep(IDLE)
s.sendall(second[10:])
expect(s, "/p4", b"4444")
time.sleep(IDLE)
s.sendall(request("/last"))
expect(s, "/last")
done(s)

# a connection that waits before its first request
s = connect()
time.sleep(IDLE)
s.sendall(request("/late"))
expect(s, "/late")
done(s)

# more idle connections than the pool of free buffers keeps
many = [connect() for _ in range(300)]
for i, c in enumerate(many):
    c.sendall(request("/many/%d" % i, b"x" * i))
for i, c in enumerate(many):
    expect(c, "/many/%d" % i, b"x" * i)
time.sleep(IDLE)
for i, c in enumerate(many):
    c.sendall(request("/again/%d" % i))
for i, c in enumerate(many):
    expect(c, "/again/%d" % i)
    done(c)
print("ok")
