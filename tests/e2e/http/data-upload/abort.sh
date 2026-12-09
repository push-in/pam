# Sends a multipart head and part of a file, checks that a temporary file
# exists while the upload is in flight, then drops the connection.
python3 - "$PORT" <<'PY'
import socket, sys, time, json, urllib.request
port = int(sys.argv[1])
boundary = "XyZ"
part = ("--%s\r\nContent-Disposition: form-data; name=\"doc\"; filename=\"cut.bin\"\r\n"
        "Content-Type: application/octet-stream\r\n\r\n" % boundary).encode()
total = len(part) + 1_000_000
s = socket.create_connection(("127.0.0.1", port))
s.sendall(("POST /upload HTTP/1.1\r\nHost: x\r\nContent-Type: multipart/form-data; boundary=%s\r\n"
           "Content-Length: %d\r\n\r\n" % (boundary, total)).encode() + part + b"z" * 200_000)
time.sleep(0.5)
def temporary():
    with urllib.request.urlopen("http://127.0.0.1:%d/temporary" % port) as r:
        return json.loads(r.read())["files"]
during = temporary()
s.close()
for _ in range(50):
    time.sleep(0.1)
    if not temporary():
        break
after = temporary()
print("during", during, "after", after)
sys.exit(0 if len(during) == 1 and after == [] else 1)
PY
