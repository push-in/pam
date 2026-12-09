#!/usr/bin/env python3
"""HTTP/1.1 network fuzzer for the PAM server (stdlib only).

    netfuzz.py PORT --cases                 deterministic smuggling/limit table
    netfuzz.py PORT --iterations N [--seed S] [--parallel P]

Random mode sends random bytes, mutated valid requests, bad chunked bodies,
conflicting framing headers, NUL bytes, obs-fold, very long lines, header
floods and pipelined mixes, some of them one byte per write. Every answer
must be a well-formed HTTP/1.1 status line; a framing error must be a 4xx
(or 501) followed by a close; nothing may stay open past the server's
timeouts. The server is pinged every 500 cases: a refused or failed ping is
a crash. Ends with "PASS|FAIL netfuzz ..." and counters.
"""
import argparse
import random
import re
import selectors
import socket
import sys
import time

HOST = "127.0.0.1"

VALID = [
    b"GET /text HTTP/1.1\r\nhost: x\r\n\r\n",
    b"GET /json?a=1&b=2 HTTP/1.1\r\nhost: x\r\nuser-agent: fuzz\r\naccept: */*\r\n\r\n",
    b"POST /echo HTTP/1.1\r\nhost: x\r\ncontent-length: 11\r\ncontent-type: text/plain\r\n\r\nhello world",
    b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: chunked\r\n\r\n5\r\nhello\r\n6;ext=1\r\n world\r\n0\r\nx-trailer: 1\r\n\r\n",
    b"HEAD /text HTTP/1.1\r\nhost: x\r\n\r\n",
    b"GET /sleep?ms=1 HTTP/1.1\r\nhost: x\r\n\r\n",
    b"GET /stream?n=3&kb=1 HTTP/1.1\r\nhost: x\r\n\r\n",
    b"GET /text HTTP/1.0\r\n\r\n",
    b"OPTIONS * HTTP/1.1\r\nhost: x\r\n\r\n",
    b"GET http://x/text HTTP/1.1\r\nhost: x\r\nconnection: keep-alive\r\n\r\n",
    b"POST /size HTTP/1.1\r\nhost: x\r\nexpect: 100-continue\r\ncontent-length: 4\r\n\r\nabcd",
]

TOKENS = [
    b"\r\n", b"\n", b"\r", b"\x00", b" ", b"\t", b":", b";", b",", b"\r\n\r\n", b"\r\n ", b"\r\n\t",
    b"transfer-encoding: chunked\r\n", b"Transfer-Encoding: chunked\r\n", b"content-length: 0\r\n",
    b"content-length: 5\r\n", b"content-length: 99999999999999999999\r\n", b"content-length: -1\r\n",
    b"transfer-encoding: gzip, chunked\r\n", b"connection: close\r\n", b"connection: upgrade\r\nupgrade: websocket\r\n",
    b"expect: 100-continue\r\n", b"ffffffffffffffff\r\n", b"0\r\n\r\n", b"HTTP/1.1", b"HTTP/2.0", b"HTTP/1.9",
    b"%00", b"%", b"\xff\xfe", b"\xc0\x80", b"/../../etc/passwd", b"?a[]=1&a[x]=2", b"x" * 300,
]


def bad_chunked(rng):
    head = b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: chunked\r\n\r\n"
    bodies = [
        b"zz\r\nhello\r\n0\r\n\r\n",
        b"ffffffffffffffff\r\nx\r\n0\r\n\r\n",
        b"fffffffffffffffff\r\n",
        b"5\r\nhelloXX0\r\n\r\n",
        b"5\r\nhel",
        b"-5\r\nhello\r\n0\r\n\r\n",
        b"0x5\r\nhello\r\n0\r\n\r\n",
        b" 5\r\nhello\r\n0\r\n\r\n",
        b"5" + b";" + b"e" * 200 + b"\r\nhello\r\n0\r\n\r\n",
        b"5\r\nhello\r\n0\r\n" + b"x-t: " + b"y" * 9000 + b"\r\n\r\n",
        b"5\nhello\n0\n\n",
        b"100000\r\n" + b"a" * 1000,
        b"%x\r\n" % (2 * 1024 * 1024) + b"a" * 100,
        b"".join(b"1\r\nz\r\n" for _ in range(rng.randint(1, 3000))) + b"0\r\n\r\n",
        b"0\r\n\r\nGET /text HTTP/1.1\r\nhost: x\r\n\r\n",
    ]
    return head + rng.choice(bodies)


def framing_conflict(rng):
    variants = [
        b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 5\r\ncontent-length: 6\r\n\r\nhello!",
        b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 5, 5\r\n\r\nhello",
        b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 5\r\ntransfer-encoding: chunked\r\n\r\n0\r\n\r\n",
        b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: chunked\r\ncontent-length: 5\r\n\r\n0\r\n\r\n",
        b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: chunked\r\ntransfer-encoding: identity\r\n\r\n0\r\n\r\n",
        b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding : chunked\r\n\r\n0\r\n\r\n",
        b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: xchunked\r\n\r\n0\r\n\r\n",
        b"POST /size HTTP/1.0\r\nhost: x\r\ntransfer-encoding: chunked\r\n\r\n0\r\n\r\n",
        b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: +5\r\n\r\nhello",
        b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 0x5\r\n\r\nhello",
        b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length:\r\n\r\n",
        b"POST /size HTTP/1.1\r\nhost: x\r\nx: y\r\n transfer-encoding: chunked\r\n\r\n0\r\n\r\n",
        b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 5\r\n\r\nhelloGET /text HTTP/1.1\r\nhost: x\r\n\r\n",
    ]
    return rng.choice(variants)


def nul_bytes(rng):
    req = bytearray(rng.choice(VALID))
    for _ in range(rng.randint(1, 3)):
        req.insert(rng.randrange(len(req) + 1), 0)
    return bytes(req)


def obs_fold(rng):
    return b"GET /text HTTP/1.1\r\nhost: x\r\nx-a: one\r\n" + rng.choice([b" ", b"\t"]) + b"two\r\n\r\n"


def long_lines(rng):
    n = rng.choice([8 * 1024, 17 * 1024, 64 * 1024, 300 * 1024])
    return rng.choice([
        b"GET /" + b"a" * n + b" HTTP/1.1\r\nhost: x\r\n\r\n",
        b"GET /text HTTP/1.1\r\nhost: x\r\nx-long: " + b"b" * n + b"\r\n\r\n",
        b"G" * n + b" / HTTP/1.1\r\n\r\n",
        b"GET /text HTTP/1.1\r\n" + b"n" * n + b": v\r\n\r\n",
    ])


def many_headers(rng):
    n = rng.choice([99, 100, 101, 256, 257, 1000, 5000])
    return b"GET /text HTTP/1.1\r\nhost: x\r\n" + b"".join(b"h%d: v\r\n" % i for i in range(n)) + b"\r\n"


def mutated(rng):
    req = bytearray(rng.choice(VALID))
    for _ in range(rng.randint(1, 6)):
        op = rng.randrange(5)
        at = rng.randrange(len(req) + 1)
        if op == 0 and req:
            req[rng.randrange(len(req))] = rng.randrange(256)
        elif op == 1:
            req[at:at] = rng.choice(TOKENS)
        elif op == 2 and req:
            del req[at:at + rng.randint(1, 8)]
        elif op == 3:
            req[at:at] = bytes(rng.randrange(256) for _ in range(rng.randint(1, 8)))
        else:
            req = req[:at] if rng.random() < 0.3 else req
    return bytes(req)


def random_bytes(rng):
    return bytes(rng.randrange(256) for _ in range(rng.randrange(1, 2048)))


def pipelined(rng):
    parts = [rng.choice([rng.choice(VALID), mutated(rng), framing_conflict(rng)]) for _ in range(rng.randint(2, 8))]
    return b"".join(parts)


GENERATORS = [
    (random_bytes, 10), (mutated, 30), (bad_chunked, 12), (framing_conflict, 12), (nul_bytes, 6), (obs_fold, 3),
    (long_lines, 4), (many_headers, 4), (pipelined, 19),
]


class Case:
    __slots__ = ("sock", "data", "sent", "received", "started", "byte_by_byte", "next_send", "closed", "kind",
                 "wait_server", "last_rx")


def status_lines(data):
    """Every response status line in a pipelined answer (best effort)."""
    # an HTTP/1.0 request is answered in HTTP/1.0, like hyper
    return [m.group(0) for m in re.finditer(rb"HTTP/1\.[01] \d{3}", data)]


def well_formed(data):
    if not data:
        return True
    if not (data.startswith(b"HTTP/1.1 ") or data.startswith(b"HTTP/1.0 ")):
        return False
    code = data[9:12]
    return code.isdigit() and data[12:13] == b" "


def run_random(args):
    rng = random.Random(args.seed)
    sel = selectors.DefaultSelector()
    stats = {"cases": 0, "answered": 0, "closed_by_server": 0, "client_gave_up": 0, "timed_out_by_server": 0,
             "malformed_answers": 0, "status_5xx": 0, "refused": 0, "lingering": 0, "byte_by_byte": 0}
    codes = {}
    failures = []
    active = 0
    started = time.monotonic()
    issued = 0

    def start_case():
        nonlocal active, issued
        gen = rng.choices([g for g, _ in GENERATORS], weights=[w for _, w in GENERATORS])[0]
        c = Case()
        c.kind = gen.__name__
        c.data = gen(rng) or b"x"  # an empty case is an idle connection (abuse.py covers it)
        c.sent = 0
        c.received = bytearray()
        c.started = time.monotonic()
        c.last_rx = c.started
        c.byte_by_byte = rng.random() < 0.01 and len(c.data) < 400
        c.wait_server = rng.random() < 0.02
        c.next_send = 0.0
        c.closed = False
        try:
            s = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
            s.setsockopt(socket.IPPROTO_TCP, socket.TCP_NODELAY, 1)
            s.setblocking(False)
            s.connect_ex((HOST, args.port))
        except OSError:
            stats["refused"] += 1
            return
        c.sock = s
        sel.register(s, selectors.EVENT_READ | selectors.EVENT_WRITE, c)
        active += 1
        issued += 1
        stats["byte_by_byte"] += c.byte_by_byte

    def finish(c, reason):
        nonlocal active
        try:
            sel.unregister(c.sock)
        except (KeyError, ValueError):
            pass
        c.sock.close()
        active -= 1
        stats["cases"] += 1
        stats[reason] += 1
        data = bytes(c.received)
        if data:
            stats["answered"] += 1
            if not well_formed(data):
                stats["malformed_answers"] += 1
                if len(failures) < 10:
                    failures.append(f"malformed answer to {c.kind}: {data[:60]!r}")
            for line in status_lines(data):
                code = line[9:12].decode("latin1", "replace")
                codes[code] = codes.get(code, 0) + 1
                if code.startswith("5") and code not in ("501", "503"):
                    stats["status_5xx"] += 1
                    if len(failures) < 10:
                        failures.append(f"{code} for {c.kind}: {c.data[:80]!r}")

    def ping():
        try:
            s = socket.create_connection((HOST, args.port), timeout=5)
            s.sendall(b"GET /text HTTP/1.1\r\nhost: x\r\nconnection: close\r\n\r\n")
            data = b""
            while True:
                chunk = s.recv(4096)
                if not chunk:
                    break
                data += chunk
            s.close()
            return data.endswith(b"hello world")
        except OSError:
            return False

    next_ping = 500
    while issued < args.iterations or active > 0:
        while active < args.parallel and issued < args.iterations:
            start_case()
        now = time.monotonic()
        for key, mask in sel.select(timeout=0.05):
            c = key.data
            if mask & selectors.EVENT_WRITE and c.sent < len(c.data):
                if c.byte_by_byte and now < c.next_send:
                    continue
                piece = c.data[c.sent:c.sent + (1 if c.byte_by_byte else 65536)]
                try:
                    c.sent += c.sock.send(piece)
                    c.next_send = now + 0.002
                except BlockingIOError:
                    pass
                except OSError:
                    finish(c, "closed_by_server")
                    continue
                if c.sent >= len(c.data):
                    sel.modify(c.sock, selectors.EVENT_READ, c)
            if mask & selectors.EVENT_READ:
                try:
                    chunk = c.sock.recv(65536)
                except BlockingIOError:
                    continue
                except OSError:
                    finish(c, "closed_by_server")
                    continue
                if not chunk:
                    finish(c, "closed_by_server")
                    continue
                c.received += chunk
                c.last_rx = now
        # client-side give up: answered and idle, or unanswered and not waiting for the server timeout
        for key in list(sel.get_map().values()):
            c = key.data
            if not isinstance(c, Case):
                continue
            age = now - c.started
            idle = now - c.last_rx
            if c.sent < len(c.data):
                if age > 30:
                    finish(c, "client_gave_up")
                continue
            if c.wait_server and c.received:
                if idle > 0.3:
                    finish(c, "client_gave_up")  # answered: keep-alive may stay open
            elif c.wait_server:
                # unanswered requests must be closed by the server within its timeouts
                if age > args.server_timeout + 3:
                    stats["lingering"] += 1
                    if len(failures) < 10:
                        failures.append(f"server kept {c.kind} open {age:.1f}s: {c.data[:80]!r}")
                    finish(c, "client_gave_up")
            elif (c.received and idle > 0.3) or age > 1.0:
                finish(c, "client_gave_up")
        if stats["cases"] >= next_ping:
            next_ping += 500
            if not ping():
                failures.append(f"server stopped answering after {stats['cases']} cases")
                break
    alive = ping()
    if not alive and not any("stopped answering" in f for f in failures):
        failures.append("server not answering at the end")
    elapsed = time.monotonic() - started
    ok = not failures and stats["malformed_answers"] == 0 and stats["lingering"] == 0 and stats["status_5xx"] == 0
    for f in failures:
        print("  " + f)
    top = ", ".join(f"{k}:{v}" for k, v in sorted(codes.items()))
    print(f"{'PASS' if ok else 'FAIL'} netfuzz cases={stats['cases']} seed={args.seed} seconds={elapsed:.0f} "
          + " ".join(f"{k}={v}" for k, v in stats.items() if k != "cases") + f" statuses=[{top}]")
    return 0 if ok else 1


# ---- deterministic table: (name, request, accepted statuses; "close" = must close after) ----
# Expectations follow the Rust server (hyper): Transfer-Encoding beats
# Content-Length (the connection then closes, so nothing can be smuggled
# behind it) and a malformed chunked body is answered 413, like to_bytes.

# src/server.rs answers its own 431 after reading the whole head: the
# connection stays usable for the next request, as it does there.
KEPT_AFTER_ERROR = {"header-64k"}

CASES = [
    ("cl-duplicate-equal", b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 5\r\ncontent-length: 5\r\n\r\nhello", None),
    ("cl-conflict", b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 5\r\ncontent-length: 6\r\n\r\nhello!", "400"),
    ("cl-list", b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 5, 5\r\n\r\nhello", None),
    ("cl-plus", b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: +5\r\n\r\nhello", "400"),
    ("cl-hex", b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 0x5\r\n\r\nhello", "400"),
    ("cl-negative", b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: -1\r\n\r\n", "400"),
    ("cl-huge", b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 99999999999999999999\r\n\r\n", "4"),
    ("cl-empty", b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length:\r\n\r\n", "400"),
    ("cl-and-te", b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 5\r\ntransfer-encoding: chunked\r\n\r\n0\r\n\r\n", "200"),
    ("te-and-cl", b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: chunked\r\ncontent-length: 5\r\n\r\n0\r\n\r\n", "200"),
    ("te-identity-last", b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: chunked\r\ntransfer-encoding: identity\r\n\r\n0\r\n\r\n", "4|501"),
    ("te-gzip-chunked", b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: gzip, chunked\r\n\r\n0\r\n\r\n", None),
    ("te-xchunked", b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: xchunked\r\n\r\n0\r\n\r\n", "4|501"),
    ("te-space-before-colon", b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding : chunked\r\n\r\n0\r\n\r\n", "400"),
    ("te-http10", b"POST /size HTTP/1.0\r\ntransfer-encoding: chunked\r\n\r\n0\r\n\r\n", None),
    ("te-chunked-uppercase", b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: CHUNKED\r\n\r\n5\r\nhello\r\n0\r\n\r\n", "200"),
    ("obs-fold", b"GET /text HTTP/1.1\r\nhost: x\r\nx-a: one\r\n two\r\n\r\n", "400"),
    ("obs-fold-te", b"POST /size HTTP/1.1\r\nhost: x\r\nx: y\r\n transfer-encoding: chunked\r\n\r\n0\r\n\r\n", "400"),
    ("nul-in-value", b"GET /text HTTP/1.1\r\nhost: x\r\nx-a: a\x00b\r\n\r\n", "400"),
    ("nul-in-name", b"GET /text HTTP/1.1\r\nhost: x\r\nx\x00a: b\r\n\r\n", "400"),
    ("nul-in-target", b"GET /te\x00xt HTTP/1.1\r\nhost: x\r\n\r\n", "400"),
    ("bare-lf-in-value", b"POST /size HTTP/1.1\r\nhost: x\r\nx-a: 1\ncontent-length: 5\r\n\r\nhello", None),
    ("bare-cr-in-value", b"GET /text HTTP/1.1\r\nhost: x\r\nx-a: a\rb\r\n\r\n", "400"),
    ("chunk-size-overflow", b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: chunked\r\n\r\nffffffffffffffffff\r\nx\r\n0\r\n\r\n", "4"),
    ("chunk-size-max64", b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: chunked\r\n\r\nffffffffffffffff\r\nx\r\n0\r\n\r\n", "4"),
    ("chunk-bad-hex", b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: chunked\r\n\r\nzz\r\nhello\r\n0\r\n\r\n", "413"),
    ("chunk-missing-crlf", b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: chunked\r\n\r\n5\r\nhelloXX0\r\n\r\n", "413"),
    ("chunk-bare-lf", b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: chunked\r\n\r\n5\nhello\n0\n\n", None),
    ("chunk-over-limit", b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: chunked\r\n\r\n%x\r\n" % (8 << 20) + b"a" * 1000, "413|408"),
    ("body-over-limit", b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: %d\r\n\r\n" % (8 << 20), "408|413"),
    ("request-line-64k", b"GET /" + b"a" * 65536 + b" HTTP/1.1\r\nhost: x\r\n\r\n", "414|431|400"),
    ("header-64k", b"GET /text HTTP/1.1\r\nhost: x\r\nx-long: " + b"b" * 65536 + b"\r\n\r\n", "431"),
    ("headers-1000", b"GET /text HTTP/1.1\r\nhost: x\r\n" + b"".join(b"h%d: v\r\n" % i for i in range(1000)) + b"\r\n", "431"),
    ("method-garbage", b"G\x01T /text HTTP/1.1\r\nhost: x\r\n\r\n", "400"),
    ("version-2", b"GET /text HTTP/2.0\r\nhost: x\r\n\r\n", "4|505"),
    ("version-garbage", b"GET /text HTTP/1.x\r\nhost: x\r\n\r\n", "400"),
    ("no-version", b"GET /text\r\nhost: x\r\n\r\n", "400"),
    ("random-binary", bytes(range(256)) * 4 + b"\r\n\r\n", "400"),
    ("smuggle-pipeline", b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 5\r\ntransfer-encoding: chunked\r\n\r\n0\r\n\r\nGET /text HTTP/1.1\r\nhost: x\r\n\r\n", "200"),
]


def run_cases(args):
    failed = 0
    for name, raw, expect in CASES:
        s = socket.create_connection((HOST, args.port), timeout=5)
        try:
            s.sendall(raw)
        except OSError:
            pass
        data = b""
        closed = False
        s.settimeout(0.3)
        end = time.monotonic() + 4
        while time.monotonic() < end:
            try:
                chunk = s.recv(65536)
            except socket.timeout:
                if data:
                    break
                continue
            except OSError:
                closed = True
                break
            if not chunk:
                closed = True
                break
            data += chunk
        s.close()
        statuses = [line[9:12].decode() for line in status_lines(data)] or ["none"]
        first = statuses[0]
        ok = True
        if expect is not None:
            ok = any(first.startswith(e) for e in expect.split("|"))
            if (first.startswith("4") or first.startswith("5")) and name not in KEPT_AFTER_ERROR:
                ok = ok and closed  # an error must end the connection
        if name in ("cl-and-te", "te-and-cl", "smuggle-pipeline"):
            ok = ok and closed and len(statuses) == 1  # chunked won: one answer, then the close
        failed += 0 if ok else 1
        print(f"{'PASS' if ok else 'FAIL'} case:{name} statuses={','.join(statuses)} closed={closed} expect={expect or 'any'}")
    print(f"{'PASS' if failed == 0 else 'FAIL'} netfuzz-cases failed={failed} of {len(CASES)}")
    return 1 if failed else 0


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("port", type=int)
    parser.add_argument("--cases", action="store_true")
    parser.add_argument("--iterations", type=int, default=20000)
    parser.add_argument("--seed", type=int, default=1)
    parser.add_argument("--parallel", type=int, default=48)
    parser.add_argument("--server-timeout", type=float, default=3.0, help="largest server read timeout (s)")
    args = parser.parse_args()
    return run_cases(args) if args.cases else run_random(args)


if __name__ == "__main__":
    sys.exit(main())
