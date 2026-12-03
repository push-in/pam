#!/usr/bin/env python3
"""Resource abuse scenarios against a running PAM server (stdlib only).

    abuse.py SCENARIO --port P --pid PID [--probe FILE] [options]

Scenarios: slowloris, header-bomb, idle-keepalive, body-limit, slow-reader,
disconnects. Each samples the server's RSS (/proc/PID/status), its open fds
(/proc/PID/fd) and, when the server has the stress probe (PAMC_PROBE_FILE),
its live connections and requests. Each prints one PASS/FAIL line.
"""
import argparse
import os
import selectors
import signal
import socket
import struct
import sys
import time

HOST = "127.0.0.1"


# ---- server sampling ----

class Server:
    def __init__(self, port, pid, probe_file):
        self.port, self.pid, self.probe_file = port, pid, probe_file

    def rss_kb(self):
        try:
            with open(f"/proc/{self.pid}/status") as f:
                for line in f:
                    if line.startswith("VmRSS:"):
                        return int(line.split()[1])
        except OSError:
            return -1
        return -1

    def fds(self):
        try:
            return len(os.listdir(f"/proc/{self.pid}/fd"))
        except OSError:
            return -1

    def alive(self):
        try:
            os.kill(self.pid, 0)
            return True
        except OSError:
            return False

    def probe(self):
        if not self.probe_file or not os.path.exists(self.probe_file):
            return {}  # no probe in this server: SIGUSR2 would terminate it
        before = os.path.getsize(self.probe_file) if os.path.exists(self.probe_file) else 0
        try:
            os.kill(self.pid, signal.SIGUSR2)
        except OSError:
            return {}
        for _ in range(100):
            time.sleep(0.01)
            if os.path.exists(self.probe_file) and os.path.getsize(self.probe_file) > before:
                break
        try:
            with open(self.probe_file) as f:
                line = f.readlines()[-1]
            return {k: int(v) for k, v in (field.split("=") for field in line.split())}
        except (OSError, IndexError, ValueError):
            return {}

    def get(self, path, timeout=10):
        s = socket.create_connection((HOST, self.port), timeout=timeout)
        s.sendall(b"GET " + path.encode() + b" HTTP/1.1\r\nhost: x\r\nconnection: close\r\n\r\n")
        data = b""
        while True:
            chunk = s.recv(65536)
            if not chunk:
                break
            data += chunk
        s.close()
        return data

    def php_memory(self):
        try:
            body = self.get("/mem").split(b"\r\n\r\n", 1)[1]
            import json
            return json.loads(body)["memory"]
        except Exception:
            return -1

    def wait_idle(self, seconds=15):
        """Waits until the probe reports no connection and no live request."""
        end = time.monotonic() + seconds
        stats = self.probe()
        while time.monotonic() < end and stats and (stats.get("connections", 0) or stats.get("live", 0)):
            time.sleep(0.2)
            stats = self.probe()
        return stats


def verdict(ok, name, **numbers):
    fields = " ".join(f"{k}={v}" for k, v in numbers.items())
    print(f"{'PASS' if ok else 'FAIL'} abuse:{name} {fields}", flush=True)
    return 0 if ok else 1


def open_many(port, count, sel=None, rcvbuf=None):
    socks = []
    for _ in range(count):
        s = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        if rcvbuf:
            s.setsockopt(socket.SOL_SOCKET, socket.SO_RCVBUF, rcvbuf)
        s.setblocking(False)
        s.connect_ex((HOST, port))
        socks.append(s)
    # wait for the connections to complete
    pending = selectors.DefaultSelector()
    for s in socks:
        pending.register(s, selectors.EVENT_WRITE)
    end = time.monotonic() + 30
    left = len(socks)
    while left and time.monotonic() < end:
        for key, _ in pending.select(timeout=0.5):
            pending.unregister(key.fileobj)
            left -= 1
    pending.close()
    return socks


def send_quiet(s, data):
    try:
        s.send(data)
        return True
    except OSError:
        return False


# ---- scenarios ----

def slowloris(srv, args):
    """N connections trickle a header byte every few seconds: the header
    deadline must cut all of them and the memory must come back."""
    n = args.connections
    rss0, fd0 = srv.rss_kb(), srv.fds()
    socks = open_many(srv.port, n)
    for s in socks:
        send_quiet(s, b"GET /text HTTP/1.1\r\nhost: x\r\n")
    t0 = time.monotonic()
    peak_rss, peak_conn = srv.rss_kb(), 0
    alive = set(range(n))
    cut_at = {}
    while alive and time.monotonic() - t0 < args.timeout_s * 3 + 10:
        time.sleep(args.interval_s)
        for i in list(alive):
            if not send_quiet(socks[i], b"x"):
                alive.discard(i)
                cut_at[i] = time.monotonic() - t0
                continue
            try:
                if socks[i].recv(4096) is not None:
                    alive.discard(i)
                    cut_at[i] = time.monotonic() - t0
            except BlockingIOError:
                pass
            except OSError:
                alive.discard(i)
                cut_at[i] = time.monotonic() - t0
        peak_rss = max(peak_rss, srv.rss_kb())
        peak_conn = max(peak_conn, srv.probe().get("connections", 0))
    for s in socks:
        s.close()
    stats = srv.wait_idle()
    time.sleep(0.5)
    rss1, fd1 = srv.rss_kb(), srv.fds()
    last_cut = max(cut_at.values()) if cut_at else None
    ok = (not alive and last_cut is not None and last_cut < args.timeout_s + 2 * args.interval_s + 2
          and fd1 <= fd0 and stats.get("connections", 0) == 0 and srv.alive())
    return verdict(ok, "slowloris", connections=n, still_open=len(alive),
                   last_cut_s=None if last_cut is None else round(last_cut, 1), header_timeout_s=args.timeout_s,
                   peak_server_connections=peak_conn, rss_kb=f"{rss0}->{peak_rss}->{rss1}", fds=f"{fd0}->{fd1}")


def header_bomb(srv, args):
    """Header blocks just under, at and over maxHeaderBytes, many at once."""
    limit = args.max_header
    rss0, fd0 = srv.rss_kb(), srv.fds()
    results = {}
    peak = rss0
    for label, size in (("under", limit - 512), ("at", limit), ("over", limit + 1), ("huge", limit * 8)):
        socks = open_many(srv.port, args.connections)
        prefix = b"GET /text HTTP/1.1\r\nhost: x\r\n"
        # maxHeaderBytes counts name + value + 4 per header (src/server.rs
        # header_bytes): host is 9, x-bomb 10 plus its value
        filler = size - (4 + 1 + 4) - (6 + 4)
        request = prefix + b"x-bomb: " + b"a" * max(filler, 0) + b"\r\n\r\n"
        statuses = {}
        for s in socks:
            s.setblocking(True)
            s.settimeout(10)
            try:
                s.sendall(request)
            except OSError:
                pass
        for s in socks:
            try:
                data = s.recv(64)
                code = data[9:12].decode() if data.startswith(b"HTTP/1.1 ") else "none"
            except OSError:
                code = "reset"
            statuses[code] = statuses.get(code, 0) + 1
            s.close()
        peak = max(peak, srv.rss_kb())
        results[label] = statuses
    stats = srv.wait_idle()
    rss1, fd1 = srv.rss_kb(), srv.fds()
    n = args.connections
    # "at" = the headers measure exactly maxHeaderBytes (accepted, as the Rust server does)
    ok = (results["under"].get("200") == n and results["at"].get("200", 0) + results["at"].get("431", 0) == n
          and all(results[k].get("431", 0) + results[k].get("reset", 0) == n for k in ("over", "huge"))
          and stats.get("connections", 0) == 0 and fd1 <= fd0 and srv.alive())
    return verdict(ok, "header-bomb", max_header_bytes=limit, connections_per_size=n,
                   statuses=str(results).replace(" ", ""), rss_kb=f"{rss0}->{peak}->{rss1}", fds=f"{fd0}->{fd1}")


def idle_keepalive(srv, args):
    """N keep-alive connections, one request each, then idle."""
    n = args.connections
    rss0, fd0 = srv.rss_kb(), srv.fds()
    t0 = time.monotonic()
    socks = open_many(srv.port, n)
    sel = selectors.DefaultSelector()
    for s in socks:
        send_quiet(s, b"GET /text HTTP/1.1\r\nhost: x\r\n\r\n")
        sel.register(s, selectors.EVENT_READ)
    answered = 0
    end = time.monotonic() + 60
    while answered < n and time.monotonic() < end:
        for key, _ in sel.select(timeout=0.5):
            try:
                data = key.fileobj.recv(4096)
            except OSError:
                data = b""
            sel.unregister(key.fileobj)
            if data.startswith(b"HTTP/1.1 200"):
                answered += 1
    setup_s = time.monotonic() - t0
    time.sleep(2)
    stats = srv.probe()
    rss_held, fd_held = srv.rss_kb(), srv.fds()
    # the server must still serve new clients while holding them
    t1 = time.monotonic()
    fresh_ok = srv.get("/text").endswith(b"hello world")
    fresh_ms = (time.monotonic() - t1) * 1000
    for s in socks:
        s.close()
    sel.close()
    after = srv.wait_idle(20)
    time.sleep(0.5)
    rss1, fd1 = srv.rss_kb(), srv.fds()
    per_conn = (rss_held - rss0) * 1024 // max(n, 1)
    ok = (answered == n and stats.get("connections", n) >= n * 0.99 and fresh_ok and after.get("connections", 0) == 0
          and fd1 <= fd0 and srv.alive())
    return verdict(ok, "idle-keepalive", connections=n, answered=answered, setup_s=round(setup_s, 1),
                   held_connections=stats.get("connections"), rss_kb=f"{rss0}->{rss_held}->{rss1}",
                   bytes_per_connection=per_conn, fds=f"{fd0}->{fd_held}->{fd1}", fresh_request_ms=round(fresh_ms, 1))


def body_limit(srv, args):
    """Bodies at and above maxBodyBytes, plain and chunked, concurrently."""
    limit = args.max_body

    def post(body_len, chunked):
        s = socket.create_connection((HOST, srv.port), timeout=20)
        if chunked:
            head = b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: chunked\r\n\r\n"
            piece = 64 * 1024
            body = bytearray()
            left = body_len
            while left > 0:
                k = min(piece, left)
                body += b"%x\r\n" % k + b"c" * k + b"\r\n"
                left -= k
            payload = head + bytes(body) + b"0\r\n\r\n"
        else:
            payload = b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: %d\r\n\r\n" % body_len + b"c" * body_len
        try:
            s.sendall(payload)
        except OSError:
            pass
        data = b""
        s.settimeout(10)
        try:
            while b"\r\n\r\n" not in data or (data.startswith(b"HTTP/1.1 200") and not data.endswith(b"}")):
                chunk = s.recv(65536)
                if not chunk:
                    break
                data += chunk
        except OSError:
            pass
        s.close()
        return data[9:12].decode() if data.startswith(b"HTTP/1.1 ") else "none", data

    rss0, fd0 = srv.rss_kb(), srv.fds()
    results = {}
    for chunked in (False, True):
        for label, size in (("max", limit), ("max+1", limit + 1), ("2x", 2 * limit)):
            code, data = post(size, chunked)
            key = f"{'chunked' if chunked else 'length'}:{label}"
            results[key] = code
            if code == "200" and not data.endswith(b'{"bytes":%d}' % size):
                results[key] = "200-wrong-body"
    # concurrent uploads at the limit: memory is bounded by connections x limit
    socks = []
    payload = b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: %d\r\n\r\n" % limit + b"c" * limit
    for _ in range(args.connections):
        s = socket.create_connection((HOST, srv.port), timeout=30)
        socks.append(s)
    peak = srv.rss_kb()
    ok_concurrent = 0
    for s in socks:
        s.sendall(payload)
        peak = max(peak, srv.rss_kb())
    for s in socks:
        data = s.recv(4096)
        ok_concurrent += data.startswith(b"HTTP/1.1 200")
        s.close()
    stats = srv.wait_idle()
    rss1, fd1 = srv.rss_kb(), srv.fds()
    expected = {"length:max": "200", "length:max+1": "413", "length:2x": "413",
                "chunked:max": "200", "chunked:max+1": "413", "chunked:2x": "413"}
    ok = (results == expected and ok_concurrent == args.connections and stats.get("connections", 0) == 0
          and fd1 <= fd0 and srv.alive())
    return verdict(ok, "body-limit", max_body_bytes=limit, statuses=str(results).replace(" ", ""),
                   concurrent_ok=f"{ok_concurrent}/{args.connections}", rss_kb=f"{rss0}->{peak}->{rss1}",
                   fds=f"{fd0}->{fd1}")


def slow_reader(srv, args):
    """A 100 MB streamed response read at a limited rate: server RSS must not
    grow with the response (backpressure)."""
    total = args.stream_mb * 1024 * 1024
    chunk_kb = 64
    n = total // (chunk_kb * 1024)
    rss0 = srv.rss_kb()
    s = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    s.setsockopt(socket.SOL_SOCKET, socket.SO_RCVBUF, 256 * 1024)
    s.settimeout(30)
    s.connect((HOST, srv.port))
    s.sendall(b"GET /stream?n=%d&kb=%d HTTP/1.1\r\nhost: x\r\nconnection: close\r\n\r\n" % (n, chunk_kb))
    received = 0
    t0 = time.monotonic()
    samples = []
    next_sample = t0
    rate = args.rate_mb * 1024 * 1024
    complete = False
    tail = b""
    while True:
        now = time.monotonic()
        # read at most `rate` bytes per second
        allowed = rate * (now - t0) - received
        if allowed <= 0:
            time.sleep(0.005)
        else:
            try:
                chunk = s.recv(int(min(allowed, 65536)))
            except OSError:
                break
            if not chunk:
                break
            received += len(chunk)
            tail = (tail + chunk)[-16:]
        if now >= next_sample:
            samples.append(srv.rss_kb())
            next_sample = now + 0.25
        if now - t0 > args.stream_mb / args.rate_mb * 3 + 30:
            break
    complete = tail.endswith(b"0\r\n\r\n")
    s.close()
    elapsed = time.monotonic() - t0
    srv.wait_idle()
    rss1 = srv.rss_kb()
    peak = max(samples) if samples else rss0
    growth_kb = peak - rss0
    ok = complete and received >= total and growth_kb < args.max_growth_mb * 1024 and srv.alive()
    return verdict(ok, "slow-reader", stream_mb=args.stream_mb, read_rate_mb_s=args.rate_mb,
                   received_mb=round(received / 1048576, 1), complete=complete, seconds=round(elapsed, 1),
                   rss_kb=f"{rss0}->peak {peak}->{rss1}", rss_growth_mb=round(growth_kb / 1024, 1),
                   limit_growth_mb=args.max_growth_mb)


def disconnects(srv, args):
    """Clients vanishing mid-request, mid-suspension and mid-stream."""
    n = args.connections
    mem0 = srv.php_memory()
    rss0, fd0 = srv.rss_kb(), srv.fds()
    counts = {}

    def linger_close(s, reset):
        if reset:
            s.setsockopt(socket.SOL_SOCKET, socket.SO_LINGER, struct.pack("ii", 1, 0))
        s.close()

    # 1. mid-request: half a body, then gone
    for i in range(n):
        s = socket.create_connection((HOST, srv.port), timeout=5)
        s.sendall(b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 1000\r\n\r\n" + b"q" * 500)
        linger_close(s, i % 2 == 1)
    counts["mid_request"] = n
    # 2. mid-suspension: the handler sleeps 300 ms, the client leaves after 20 ms
    socks = []
    for i in range(n):
        s = socket.create_connection((HOST, srv.port), timeout=5)
        s.sendall(b"GET /sleep?ms=300 HTTP/1.1\r\nhost: x\r\n\r\n")
        socks.append(s)
    time.sleep(0.05)
    live_suspended = srv.probe().get("live")
    for i, s in enumerate(socks):
        linger_close(s, i % 2 == 1)
    counts["mid_suspension"] = n
    # 3. mid-stream: read some of a 64 MB stream, then gone
    for i in range(max(n // 4, 1)):
        s = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        s.setsockopt(socket.SOL_SOCKET, socket.SO_RCVBUF, 64 * 1024)
        s.settimeout(5)
        s.connect((HOST, srv.port))
        s.sendall(b"GET /stream?n=1024&kb=64 HTTP/1.1\r\nhost: x\r\n\r\n")
        got = 0
        while got < 100 * 1024 + i * 4096:
            chunk = s.recv(65536)
            if not chunk:
                break
            got += len(chunk)
        linger_close(s, i % 2 == 1)
    counts["mid_stream"] = max(n // 4, 1)
    stats = srv.wait_idle(20)
    # PHP heap after the cancelled Fibers (a few warm-up requests first)
    for _ in range(20):
        srv.get("/text")
    mem1 = srv.php_memory()
    rss1, fd1 = srv.rss_kb(), srv.fds()
    ok = (stats.get("connections", 0) == 0 and stats.get("live", 0) == 0 and fd1 <= fd0 and srv.alive()
          and (mem0 < 0 or mem1 - mem0 < 256 * 1024))
    return verdict(ok, "disconnects", **counts, live_while_suspended=live_suspended,
                   live_after=stats.get("live"), connections_after=stats.get("connections"),
                   php_memory=f"{mem0}->{mem1}", rss_kb=f"{rss0}->{rss1}", fds=f"{fd0}->{fd1}")


def cpu_seconds(pid):
    with open(f"/proc/{pid}/stat") as f:
        fields = f.read().rsplit(")", 1)[1].split()
    return (int(fields[11]) + int(fields[12])) / os.sysconf("SC_CLK_TCK")


def fd_exhaustion(srv, args):
    """More connections than the server has file descriptors: the accept
    path must back off (no busy loop) and recover once clients leave."""
    socks = open_many(srv.port, args.connections)
    for s in socks:
        send_quiet(s, b"GET /text HTTP/1.1\r\nhost: x\r\n\r\n")
    time.sleep(1)
    cpu0 = cpu_seconds(srv.pid)
    time.sleep(3)
    cpu = cpu_seconds(srv.pid) - cpu0
    fds_full = srv.fds()
    for s in socks:
        s.close()
    srv.wait_idle(20)
    time.sleep(1)
    try:
        recovered = srv.get("/text", timeout=5).endswith(b"hello world")
    except OSError:
        recovered = False
    ok = cpu < 0.5 and recovered and srv.alive()
    return verdict(ok, "fd-exhaustion", connections=args.connections, server_fds_at_limit=fds_full,
                   server_cpu_s_over_3s_idle=round(cpu, 2), recovered=recovered)


SCENARIOS = {"fd-exhaustion": fd_exhaustion, "slowloris": slowloris, "header-bomb": header_bomb, "idle-keepalive": idle_keepalive,
             "body-limit": body_limit, "slow-reader": slow_reader, "disconnects": disconnects}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("scenario", choices=sorted(SCENARIOS))
    parser.add_argument("--port", type=int, required=True)
    parser.add_argument("--pid", type=int, required=True)
    parser.add_argument("--probe", default=os.environ.get("PAMC_PROBE_FILE"))
    parser.add_argument("--connections", type=int, default=100)
    parser.add_argument("--interval-s", type=float, default=2.0)
    parser.add_argument("--timeout-s", type=float, default=5.0, help="server header timeout")
    parser.add_argument("--max-header", type=int, default=16 * 1024)
    parser.add_argument("--max-body", type=int, default=1024 * 1024)
    parser.add_argument("--stream-mb", type=int, default=100)
    parser.add_argument("--rate-mb", type=float, default=25.0)
    parser.add_argument("--max-growth-mb", type=float, default=16.0)
    args = parser.parse_args()
    srv = Server(args.port, args.pid, args.probe)
    return SCENARIOS[args.scenario](srv, args)


if __name__ == "__main__":
    sys.exit(main())
