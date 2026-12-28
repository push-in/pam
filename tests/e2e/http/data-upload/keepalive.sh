# An upload on a keep-alive connection, then a request with a shorter head on
# the same connection: it is answered at once. The parser used to resume the
# head search where the upload's longer head ended, so the short head was never
# found and the connection sat silent until the header read timeout closed it.
python3 - "$PORT" <<'PY'
import socket, sys, time
port = int(sys.argv[1])
boundary = "KeepAliveBoundary0123456789"
def read_response(s):
    data = b""
    while b"\r\n\r\n" not in data:
        chunk = s.recv(65536)
        if not chunk:
            return None
        data += chunk
    head, _, rest = data.partition(b"\r\n\r\n")
    length = next((int(line.split(b":", 1)[1]) for line in head.split(b"\r\n") if line.lower().startswith(b"content-length:")), 0)
    while len(rest) < length:
        chunk = s.recv(65536)
        if not chunk:
            return None
        rest += chunk
    return head.split(b"\r\n", 1)[0]
cases = {
    "file": ("--%s\r\nContent-Disposition: form-data; name=\"doc\"; filename=\"a.bin\"\r\n\r\n%s\r\n--%s--\r\n" % (boundary, "x" * 3000, boundary), ""),
    "text only": ("--%s\r\nContent-Disposition: form-data; name=\"title\"\r\n\r\nhello\r\n--%s--\r\n" % (boundary, boundary), ""),
    "chunked": ("--%s\r\nContent-Disposition: form-data; name=\"doc\"; filename=\"c.bin\"\r\n\r\n%s\r\n--%s--\r\n" % (boundary, "y" * 5000, boundary), "chunked"),
}
failed = False
for name, (body, mode) in cases.items():
    payload = body.encode()
    framing = "Transfer-Encoding: chunked\r\n" if mode else "Content-Length: %d\r\n" % len(payload)
    if mode:
        payload = b"%x\r\n%s\r\n0\r\n\r\n" % (len(payload), payload)
    s = socket.create_connection(("127.0.0.1", port))
    s.settimeout(5)
    s.sendall(("POST /upload HTTP/1.1\r\nHost: localhost\r\nUser-Agent: keep-alive-check/1.0\r\n"
               "Content-Type: multipart/form-data; boundary=%s\r\n%s\r\n" % (boundary, framing)).encode() + payload)
    first = read_response(s)
    started = time.monotonic()
    s.sendall(b"GET /temporary HTTP/1.1\r\nHost: x\r\n\r\n")
    try:
        second = read_response(s)
    except socket.timeout:
        second = None
    elapsed = time.monotonic() - started
    s.close()
    print(name, first, second, "%.2fs" % elapsed)
    failed = failed or first != b"HTTP/1.1 200 OK" or second != b"HTTP/1.1 200 OK" or elapsed > 2
sys.exit(1 if failed else 0)
PY
