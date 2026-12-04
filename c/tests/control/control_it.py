"""Black-box tests of `pam start --admin-address / --ingress-address / --pool`.

Ports tests/cluster.rs (routes_requests_to_isolated_specialized_pools,
exposes_independent_health_and_aggregate_metrics) and the admin token rules.
Prints a normalized transcript; run it with the Rust and the C binary and
diff the two:

    python3 -I c/tests/control/control_it.py PAM_BINARY OUT_FILE

Exit status 1 when a hard check failed. Only processes this script started
are signalled (each `pam start` runs in its own session).
"""
import json
import os
import re
import signal
import socket
import subprocess
import sys
import tempfile
import time

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.abspath(os.path.join(HERE, "..", "..", ".."))
sys.path.insert(0, os.path.join(ROOT, "tests", "e2e", "lib"))
from wsclient import Client  # noqa: E402

PAM = os.path.abspath(sys.argv[1])
OUT = sys.argv[2]
lines = []
failures = []
TOKEN = "0123456789abcdef0123456789abcdef-token"


def log(text):
    lines.append(text)


def check(condition, message):
    if not condition:
        failures.append(message)
        log("FAIL " + message)


def free_port():
    s = socket.socket()
    s.bind(("127.0.0.1", 0))
    port = s.getsockname()[1]
    s.close()
    return port


def raw(port, request, timeout=5):
    s = socket.create_connection(("127.0.0.1", port), timeout=timeout)
    s.sendall(request.encode() if isinstance(request, str) else request)
    data = b""
    try:
        while True:
            chunk = s.recv(65536)
            if not chunk:
                break
            data += chunk
    except socket.timeout:
        pass
    s.close()
    return data.decode("latin-1")


def get(port, path, headers="", method="GET", body=None):
    request = f"{method} {path} HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n{headers}"
    if body is not None:
        request += f"Content-Length: {len(body)}\r\n\r\n{body}"
    else:
        request += "\r\n"
    try:
        return raw(port, request)
    except OSError as error:
        return f"ERROR {error}"


def split(response):
    head, _, body = response.partition("\r\n\r\n")
    status = head.split("\r\n")[0]
    headers = {}
    for line in head.split("\r\n")[1:]:
        name, _, value = line.partition(":")
        headers[name.strip().lower()] = value.strip()
    return status, headers, body


def dechunk(body):
    out, rest = "", body
    while rest:
        size_text, _, rest = rest.partition("\r\n")
        size = int(size_text.split(";")[0], 16)
        if size == 0:
            break
        out += rest[:size]
        rest = rest[size + 2:]
    return out


def normalize(text, ports):
    text = re.sub(r'"pid": ?\d+', '"pid":<PID>', text)
    text = re.sub(r'pid="\d+"', 'pid="<PID>"', text)
    for name, port in ports.items():
        text = text.replace(str(port), f"<{name}>")
    text = re.sub(r"\d+\.\d{6}", "<F>", text)
    return text


class Cluster:
    def __init__(self, args, env=None, cwd=HERE):
        self.env = dict(os.environ)
        self.env.update({"NO_COLOR": "1", "PAM_COLOR": "never"})
        self.env.update(env or {})
        self.stderr = tempfile.TemporaryFile()
        self.process = subprocess.Popen([PAM, "start", "server.php", *args], cwd=cwd, env=self.env,
                                        stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=self.stderr,
                                        start_new_session=True)

    def wait_ready(self, admin, workers, timeout=30):
        deadline = time.time() + timeout
        while time.time() < deadline:
            if self.process.poll() is not None:
                return False
            response = get(admin, "/ready")
            if response.startswith("HTTP/1.1 200") and f'"readyWorkers":{workers}' in response:
                return True
            time.sleep(0.05)
        return False

    def stop(self):
        if self.process.poll() is None:
            os.kill(self.process.pid, signal.SIGTERM)
            try:
                self.process.wait(20)
            except subprocess.TimeoutExpired:
                os.killpg(self.process.pid, signal.SIGKILL)  # our own session only
                self.process.wait()
        return self.process.returncode

    def errors(self):
        self.stderr.seek(0)
        return self.stderr.read().decode(errors="replace")


def worker_pids(admin):
    _, _, body = split(get(admin, "/ready"))
    try:
        return {w["pool"]: w["pid"] for w in json.loads(body)["workers"]}
    except ValueError:
        return {}


def metric(text, name):
    for line in text.splitlines():
        if line.startswith(name + " "):
            return float(line.split()[1])
    return -1


def pools_scenario():
    log("== pools and ingress")
    port, admin = free_port(), free_port()
    ports = {"INGRESS": port, "ADMIN": admin}
    cluster = Cluster(["--ingress-address", f"127.0.0.1:{port}", "--pool", "api=1@/api,/a/very-long-prefix",
                       "--pool", "admin=1@/api/admin", "--pool", "web=1@*", "--startup-timeout", "10000",
                       "--admin-address", f"127.0.0.1:{admin}"], {"PAM_TEST_PORT": "3000"})
    try:
        ready = cluster.wait_ready(admin, 3)
        check(ready, "pool cluster ready: " + cluster.errors()[-2000:])
        if not ready:
            return
        for path in ["/api/pool", "/pool", "/api/admin/pool", "/a/very-long-prefix/x", "/api", "/apix", "/api/",
                     "/api/admin", "/api/adminx", "/api/pool?q=1"]:
            status, headers, body = split(get(port, path, "X-Forwarded-For: 6.6.6.6\r\nX-Pam-Worker-Pool: forged\r\n"))
            log(f"GET {path} -> {status} {headers.get('content-type')} {normalize(body, ports)}")
        status, headers, body = split(get(port, "/echo", method="POST", body="hello ingress"))
        log(f"POST /echo length -> {status} {body}")
        request = ("POST /echo HTTP/1.1\r\nHost: x\r\nConnection: close\r\nTransfer-Encoding: chunked\r\n\r\n"
                   "5\r\nhello\r\n7\r\n chunks\r\n0\r\n\r\n")
        status, headers, body = split(raw(port, request))
        log(f"POST /echo chunked -> {status} {body}")
        status, headers, body = split(get(port, "/chunks"))
        log(f"GET /chunks -> {status} te={headers.get('transfer-encoding')} {dechunk(body)!r}")
        status, headers, body = split(get(port, "/big"))
        log(f"GET /big -> {status} {len(body)} bytes")
        # keep-alive: two pools on one client connection
        s = socket.create_connection(("127.0.0.1", port), timeout=5)
        s.sendall(b"GET /api/pool HTTP/1.1\r\nHost: x\r\n\r\nGET /pool HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
        data = b""
        while True:
            chunk = s.recv(65536)
            if not chunk:
                break
            data += chunk
        s.close()
        pools = re.findall(rb'"pool":"(\w+)"', data)
        log(f"keep-alive pipelined pools -> {pools}")
        # WebSocket through the ingress
        try:
            ws = Client("127.0.0.1", port, path="/ws")
            log(f"ws welcome -> {ws.expect_event('welcome')}")
            ws.send_event("echo", {"n": 1})
            log(f"ws echo -> {ws.expect_event('echo')}")
            ws.close()
        except Exception as error:  # noqa: BLE001
            check(False, f"websocket through the ingress: {error!r}")
        http1_edges(port, ports)
        h2c_section(port, cluster)
        pids = worker_pids(admin)
        log(f"ready pools -> {sorted(pids)}")
        # a crash in the API pool does not interrupt the web pool
        os.kill(pids["api"], signal.SIGKILL)
        log("after api kill /pool -> " + split(get(port, "/pool"))[0])
        deadline = time.time() + 10
        recovered = False
        while time.time() < deadline:
            if '"pool":"api"' in get(port, "/api/pool"):
                recovered = True
                break
            time.sleep(0.05)
        check(recovered, "api pool recovered after a crash")
        deadline = time.time() + 3
        metrics = ""
        while time.time() < deadline:
            metrics = get(admin, "/metrics")
            if 'pam_pool_http_requests_total{pool="api"}' in metrics:
                break
            time.sleep(0.02)
        for name in ['pam_pool_workers{pool="api"} 1', 'pam_pool_workers{pool="web"} 1',
                     'pam_pool_workers{pool="admin"} 1', "pam_cluster_workers 3"]:
            log(f"metrics has {name} -> {name in metrics}")
        os.kill(cluster.process.pid, signal.SIGHUP)
        deadline = time.time() + 15
        reloaded = False
        while time.time() < deadline:
            response = get(admin, "/ready")
            if '"generation":2' in response and response.startswith("HTTP/1.1 200"):
                reloaded = True
                break
            time.sleep(0.05)
        check(reloaded, "generation 2 ready after SIGHUP")
        log("after reload /api/pool -> " + normalize(split(get(port, "/api/pool"))[2], ports))
        log("after reload /pool -> " + normalize(split(get(port, "/pool"))[2], ports))
    finally:
        log(f"exit -> {cluster.stop()}")


def http1_edges(port, ports):
    """Raw HTTP/1.1 exchanges whose framing the ingress (hyper) decides: HEAD, 100-continue, no Host,
    absolute-form. Header lines are sorted: their order is the pool worker's, not the ingress's."""
    def show(text):
        text = re.sub(r"date: [^\r\n]*", "date: <date>", text, flags=re.I)
        parts = []
        while "\r\n\r\n" in text and text.startswith("HTTP/"):
            head, text = text.split("\r\n\r\n", 1)
            lines = head.split("\r\n")
            parts.append("\r\n".join([lines[0], *sorted(lines[1:])]))
        parts.append(text)
        return normalize("\r\n\r\n".join(parts), ports)
    cases = [
        ("HEAD", "HEAD /pool HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n"),
        ("expect", "POST /echo HTTP/1.1\r\nHost: x\r\nContent-Length: 4\r\nExpect: 100-continue\r\n"
                   "Connection: close\r\n\r\nping"),
        ("expect, empty body", "POST /echo HTTP/1.1\r\nHost: x\r\nContent-Length: 0\r\nExpect: 100-continue\r\n"
                               "Connection: close\r\n\r\n"),
        ("no host", "GET /pool HTTP/1.1\r\nConnection: close\r\n\r\n"),
        ("absolute", "GET http://example.test/api/pool?q=2 HTTP/1.1\r\nHost: example.test\r\nConnection: close\r\n\r\n"),
    ]
    for name, request in cases:
        try:
            log(f"http1 {name} -> {show(raw(port, request))!r}")
        except OSError as error:
            log(f"http1 {name} -> ERROR {error}")


FRAME_NAMES = {0: "DATA", 1: "HEADERS", 3: "RST_STREAM", 4: "SETTINGS", 6: "PING", 7: "GOAWAY", 8: "WINDOW_UPDATE"}


class H2Raw:
    """A cleartext HTTP/2 client (prior knowledge) that logs every frame the server sends."""

    def __init__(self, port):
        import hpack
        self.socket = socket.create_connection(("127.0.0.1", port), timeout=5)
        self.encoder, self.decoder = hpack.Encoder(), hpack.Decoder()
        self.buffer = b""
        self.socket.sendall(b"PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n" + self.frame(4, 0, 0, b""))

    @staticmethod
    def frame(kind, flags, stream, payload):
        return len(payload).to_bytes(3, "big") + bytes([kind, flags]) + stream.to_bytes(4, "big") + payload

    def send(self, kind, flags, stream, payload=b""):
        self.socket.sendall(self.frame(kind, flags, stream, payload))

    def headers(self, stream, pairs, end_stream):
        self.send(1, 0x4 | (0x1 if end_stream else 0), stream, self.encoder.encode(pairs))

    def read(self, until, limit=2.0):
        """Frames until until(frames) is true or nothing arrives for `limit` seconds."""
        frames = []
        self.socket.settimeout(limit)
        while not until(frames):
            while len(self.buffer) >= 9 and len(self.buffer) >= 9 + int.from_bytes(self.buffer[:3], "big"):
                length = int.from_bytes(self.buffer[:3], "big")
                kind, flags = self.buffer[3], self.buffer[4]
                stream = int.from_bytes(self.buffer[5:9], "big") & 0x7FFFFFFF
                payload = self.buffer[9:9 + length]
                self.buffer = self.buffer[9 + length:]
                frames.append((kind, flags, stream, payload))
                if kind == 4 and not flags & 1:
                    self.send(4, 1, 0)  # ACK the server's SETTINGS
                if until(frames):
                    return frames
            try:
                chunk = self.socket.recv(65536)
            except socket.timeout:
                break
            if not chunk:
                frames.append(("EOF", 0, 0, b""))
                break
            self.buffer += chunk
        return frames

    def describe(self, frames):
        out = []
        for kind, flags, stream, payload in frames:
            if kind == "EOF":
                out.append("EOF")
            elif kind == 1:
                pairs = [(n, "<date>" if n == "date" else v) for n, v in self.decoder.decode(payload)]
                out.append(f"HEADERS s{stream} f{flags} {pairs}")
            elif kind == 0:
                out.append(f"DATA s{stream} f{flags} {payload.decode(errors='replace')!r}")
            else:
                out.append(f"{FRAME_NAMES.get(kind, kind)} s{stream} f{flags} {payload.hex()}")
        return out

    def close(self):
        self.socket.close()


def stream_done(stream):
    return lambda frames: any(f[2] == stream and (f[0] == 3 or (f[0] in (0, 1) and f[1] & 1)) for f in frames
                              if f[0] != "EOF") or any(f[0] == "EOF" for f in frames)


def h2c_section(port, cluster):
    """h2c with prior knowledge on the ingress, proxied to the pools as HTTP/1.1. Deliberately not Rust's
    transcript: Rust 2.2.27 (hyper's auto server, then an HTTP/1-only hyper client) answered every routed
    stream 503 "client error (UserUnsupportedVersion)"."""
    try:
        c = H2Raw(port)
        log("h2c initial -> " + str(c.describe(c.read(lambda f: sum(1 for x in f if x[0] == 8) >= 1))))
        authority = ("authority", f"127.0.0.1:{port}")
        c.headers(1, [(":method", "GET"), (":path", "/api/pool"), (":scheme", "http"), (":" + authority[0], authority[1])], True)
        log("h2c GET /api/pool -> " + str(c.describe(c.read(stream_done(1)))))
        c.headers(3, [(":method", "GET"), (":path", "/pool?x=1"), (":scheme", "http"), (":" + authority[0], authority[1]),
                      ("x-forwarded-for", "6.6.6.6")], True)
        log("h2c GET /pool -> " + str(c.describe(c.read(stream_done(3)))))
        c.headers(5, [(":method", "POST"), (":path", "/echo"), (":scheme", "http"), (":" + authority[0], authority[1]),
                      ("content-length", "5")], False)
        log("h2c POST /echo (body pending) -> " + str(c.describe(c.read(stream_done(5), limit=0.3))))
        c.send(0, 1, 5, b"hello")
        log("h2c POST /echo body -> " + str(c.describe(c.read(stream_done(5)))))
        c.send(6, 0, 0, b"12345678")
        log("h2c PING -> " + str(c.describe(c.read(lambda f: any(x[0] == 6 for x in f)))))
        c.headers(7, [(":method", "GET"), (":path", "/chunks"), (":scheme", "http"), (":" + authority[0], authority[1])], True)
        log("h2c GET /chunks -> " + str(c.describe(c.read(stream_done(7)))))
        c.close()
        result = subprocess.run(["curl", "-s", "-i", "--http2-prior-knowledge", f"http://127.0.0.1:{port}/api/admin/pool"],
                                capture_output=True, text=True, timeout=30)
        text = re.sub(r"date: [^\r\n]*", "date: <date>", result.stdout)
        log(f"curl --http2-prior-knowledge -> {result.returncode} {text!r}")
    except Exception as error:  # noqa: BLE001
        check(False, f"h2c through the ingress: {error!r}")
    errors = [line for line in cluster.errors().splitlines() if "unavailable" in line]
    log(f"ingress errors -> {errors}")


def health_scenario():
    log("== health and aggregate metrics")
    port, admin = free_port(), free_port()
    ports = {"PORT": port, "ADMIN": admin}
    state = tempfile.mkdtemp() + "/state/master.json"
    cluster = Cluster(["--workers", "2", "--admin-address", f"127.0.0.1:{admin}", "--state-file", state],
                      {"PAM_TEST_PORT": str(port)})
    try:
        ready = cluster.wait_ready(admin, 2)
        check(ready, "two-worker cluster ready: " + cluster.errors()[-2000:])
        if not ready:
            return
        for path in ["/live", "/startup", "/ready"]:
            response = get(admin, path)
            status, headers, body = split(response)
            body_json = json.loads(body)
            body_json["workers"] = sorted(body_json["workers"], key=lambda w: w["id"])
            headers.pop("content-length", None)  # pid digits vary
            log(f"{path} -> {status} {sorted(headers.items())} {normalize(json.dumps(body_json), ports)}")
        with open(state) as handle:
            log("state adminAddress -> " + normalize(str(json.load(handle).get("adminAddress")), ports))
        deadline = time.time() + 1
        metrics = get(admin, "/metrics")
        while metric(metrics, "pam_http_active_requests") != 0 and time.time() < deadline:
            time.sleep(0.02)
            metrics = get(admin, "/metrics")
        status, headers, body = split(metrics)
        headers.pop("content-length", None)
        log(f"/metrics -> {status} {sorted(headers.items())}")
        names = [line.split("{")[0].split(" ")[0] for line in body.splitlines() if not line.startswith("#")]
        log("metric names -> " + " ".join(dict.fromkeys(names)))
        log("metric types -> " + str(len([line for line in body.splitlines() if line.startswith("# TYPE")])))
        series = [normalize(line.rsplit(" ", 1)[0], ports) for line in body.splitlines()]
        log("metric series -> " + " | ".join(series))
        for name in ["pam_cluster_ready 1", "pam_cluster_workers 2", "pam_http_errors_total 0",
                     "# TYPE pam_http_request_duration_seconds histogram",
                     'pam_http_request_duration_seconds_bucket{le="+Inf"}']:
            log(f"metrics has {name!r} -> {name in body}")
        baseline = metric(body, "pam_http_requests_total")
        for _ in range(10):
            get(port, "/ping")
        deadline = time.time() + 2
        flushed = False
        while time.time() < deadline:
            current = get(admin, "/metrics")
            if metric(current, "pam_http_requests_total") >= baseline + 10 and metric(current, "pam_http_active_requests") == 0:
                flushed = True
                break
            time.sleep(0.02)
        check(flushed, "cluster metrics flushed after 10 requests")
        log(f"metrics flushed -> {flushed}")
        top = subprocess.run([PAM, "top", f"http://127.0.0.1:{admin}", "--iterations", "1", "--interval-ms", "1"],
                             capture_output=True, text=True, env=cluster.env, timeout=30)
        log(f"pam top -> {top.returncode} {'pam_http_requests_total' in top.stdout}")
        top = subprocess.run([PAM, "top", f"http://127.0.0.1:{admin}", "--iterations", "1", "--interval-ms", "1", "--json"],
                             capture_output=True, text=True, env=cluster.env, timeout=30)
        log(f"pam top --json -> {top.returncode} {'schemaVersion' in top.stdout}")
        status, headers, body = split(get(admin, "/diagnostics"))
        diagnostics = json.loads(body)
        diagnostics["workers"] = sorted(diagnostics["workers"], key=lambda w: w["workerId"])
        for w in diagnostics["workers"]:
            for key in ("currentLagMicros", "maxLagMicros", "averageLagMicros", "lagSampleCount"):
                w[key] = "<N>"
        log(f"/diagnostics -> {status} {normalize(json.dumps(diagnostics), ports)}")
        for method, path in [("POST", "/ready"), ("GET", "/nope"), ("GET", "/ready?x=1"), ("HEAD", "/live")]:
            log(f"{method} {path} -> {normalize(get(admin, path, method=method), ports)!r}")
        log(f"garbage -> {raw(admin, 'hello')!r}")
    finally:
        log(f"exit -> {cluster.stop()}")


def token_scenario():
    log("== admin token")
    port, admin = free_port(), free_port()
    cluster = Cluster(["--workers", "1", "--admin-address", f"127.0.0.1:{admin}"],
                      {"PAM_TEST_PORT": str(port), "PAM_ADMIN_TOKEN": TOKEN})
    try:
        deadline = time.time() + 30
        while time.time() < deadline and not get(admin, "/startup", f"Authorization: Bearer {TOKEN}\r\n").startswith("HTTP/1.1 200"):
            time.sleep(0.05)
        for headers in ["", "Authorization: Bearer wrong\r\n", f"Authorization: Bearer {TOKEN}\r\n",
                        f"authorization:   Bearer {TOKEN}  \r\n", f"Authorization: bearer {TOKEN}\r\n",
                        f"Authorization: Basic x\r\nAuthorization: Bearer {TOKEN}\r\n"]:
            log(f"token {headers.strip()!r} -> {split(get(admin, '/startup', headers))[0]}")
        log("401 raw -> " + repr(get(admin, "/metrics")))
        log("401 before 405 -> " + split(get(admin, "/live", method="POST"))[0])
    finally:
        log(f"exit -> {cluster.stop()}")
    directory = tempfile.mkdtemp()
    file_token = os.path.join(directory, "token")
    with open(file_token, "w") as handle:
        handle.write(TOKEN + "\r\n")
    os.chmod(file_token, 0o600)
    port, admin = free_port(), free_port()
    cluster = Cluster(["--workers", "1", "--admin-address", f"127.0.0.1:{admin}"],
                      {"PAM_TEST_PORT": str(port), "PAM_ADMIN_TOKEN_FILE": file_token})
    try:
        deadline = time.time() + 30
        ok = False
        while time.time() < deadline:
            if get(admin, "/live", f"Authorization: Bearer {TOKEN}\r\n").startswith("HTTP/1.1 200"):
                ok = True
                break
            time.sleep(0.05)
        log(f"token file (CRLF) -> {ok} {split(get(admin, '/live'))[0]}")
    finally:
        log(f"exit -> {cluster.stop()}")


def states_scenario():
    """Busy while PHP runs (async wait or a blocked engine), Ready after; Rust's 100 ms publishing."""
    log("== worker states")
    port, admin = free_port(), free_port()
    cluster = Cluster(["--workers", "1", "--admin-address", f"127.0.0.1:{admin}"], {"PAM_TEST_PORT": str(port)})
    try:
        ready = cluster.wait_ready(admin, 1)
        check(ready, "one-worker cluster ready: " + cluster.errors()[-2000:])
        if not ready:
            return
        time.sleep(1.2)  # past the startup publishes

        def states():
            status, _, body = split(get(admin, "/ready"))
            data = json.loads(body)
            _, _, diagnostics = split(get(admin, "/diagnostics"))
            codes = [w["lifecycleCode"] for w in json.loads(diagnostics)["workers"]]
            return f"{status} ready={data['readyWorkers']} states={[w['state'] for w in data['workers']]} lifecycle={codes}"

        import threading
        for path in ("/delay", "/block"):
            log(f"idle before {path} -> {states()}")
            result = {}
            worker = threading.Thread(target=lambda: result.update(response=get(port, path)))
            worker.start()
            time.sleep(0.6)
            log(f"during {path} -> {states()}")
            worker.join(10)
            log(f"{path} answered -> {split(result.get('response', ''))[2]!r}")
            time.sleep(0.5)
            log(f"after {path} -> {states()}")
    finally:
        log(f"exit -> {cluster.stop()}")


def run_error(args, env=None):
    environment = dict(os.environ)
    environment.update({"NO_COLOR": "1", "PAM_COLOR": "never", "PAM_TEST_PORT": str(free_port())})
    environment.update(env or {})
    result = subprocess.run([PAM, "start", "server.php", *args], cwd=HERE, env=environment, capture_output=True, text=True,
                            timeout=60, start_new_session=True)
    return result.returncode, result.stderr


def errors_scenario():
    log("== start errors")
    directory = tempfile.mkdtemp()
    link = os.path.join(directory, "link")
    target = os.path.join(directory, "target")
    with open(target, "w") as handle:
        handle.write(TOKEN)
    os.symlink(target, link)
    short = os.path.join(directory, "short")
    with open(short, "w") as handle:
        handle.write("short\n")
    big = os.path.join(directory, "big")
    with open(big, "w") as handle:
        handle.write("x" * 300)
    busy = socket.socket()
    busy.bind(("127.0.0.1", 0))
    busy.listen(1)
    busy_port = busy.getsockname()[1]
    cases = [
        (["--admin-address", "0.0.0.0:1"], {}),
        (["--admin-address", "127.0.0.1:1"], {"PAM_ADMIN_TOKEN": "short"}),
        (["--admin-address", "127.0.0.1:1"], {"PAM_ADMIN_TOKEN": TOKEN, "PAM_ADMIN_TOKEN_FILE": target}),
        (["--admin-address", "127.0.0.1:1"], {"PAM_ADMIN_TOKEN_FILE": link}),
        (["--admin-address", "127.0.0.1:1"], {"PAM_ADMIN_TOKEN_FILE": short}),
        (["--admin-address", "127.0.0.1:1"], {"PAM_ADMIN_TOKEN_FILE": big}),
        (["--admin-address", "127.0.0.1:1"], {"PAM_ADMIN_TOKEN_FILE": os.path.join(directory, "missing")}),
        (["--admin-address", "nope"], {}),
        (["--admin-address", f"127.0.0.1:{busy_port}", "--workers", "1"], {}),
        (["--ingress-address", f"127.0.0.1:{busy_port}", "--pool", "web=1@*"], {}),
        (["--pool", "web=1@*"], {}),
        (["--ingress-address", "127.0.0.1:1", "--pool", "web=1@/x"], {}),
    ]
    for args, env in cases:
        code, stderr = run_error(args, env)
        text = stderr.replace(directory, "<DIR>").replace(str(busy_port), "<BUSY>")
        text = "\n".join(line for line in text.splitlines() if "control plane listening" not in line)
        shown = " ".join(args).replace(str(busy_port), "<BUSY>")
        log(f"start {shown} {sorted(env)} -> {code} {text.strip()!r}")
    busy.close()


def main():
    only = os.environ.get("CONTROL_IT_ONLY")  # e.g. pools,health: a subset while developing
    for scenario in (errors_scenario, token_scenario, health_scenario, states_scenario, pools_scenario):
        if only and scenario.__name__.split("_")[0] not in only.split(","):
            continue
        try:
            scenario()
        except Exception as error:  # noqa: BLE001
            check(False, f"{scenario.__name__}: {error!r}")
    with open(OUT, "w") as handle:
        handle.write("\n".join(lines) + "\n")
    print("\n".join(lines))
    if failures:
        print(f"{len(failures)} failure(s)", file=sys.stderr)
        sys.exit(1)


main()
