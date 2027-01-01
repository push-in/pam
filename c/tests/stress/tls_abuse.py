#!/usr/bin/env python3
"""TLS abuse scenarios against a running `pam` TLS server (run-tls-abuse.sh).

  tls_abuse.py SCENARIO --port N --pid PID [--workers N]

Every scenario ends by checking that the server still answers over TLS and
that its open descriptors went back near the baseline (no leaked sockets).
"""
import argparse
import os
import random
import socket
import ssl
import struct
import sys
import time

HOST = "127.0.0.1"


def context(alpn=None):
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
    ctx.check_hostname = False
    ctx.verify_mode = ssl.CERT_NONE
    if alpn:
        ctx.set_alpn_protocols(alpn)
    return ctx


def connect(port, ctx=None, session=None, timeout=10):
    raw = socket.create_connection((HOST, port), timeout=timeout)
    return (ctx or context(["http/1.1"])).wrap_socket(raw, server_hostname="localhost", session=session)


class Responses:
    """Reads the HTTP/1.1 responses (Content-Length bodies) of one connection
    in order. Bytes past one response are the start of the next: pipelined
    responses can share a TLS record, since a helper thread (PAM_TLS_THREADS)
    encrypts whatever the worker wrote by the time it reads, and the worker
    answers a pipeline without waiting."""

    def __init__(self, sock):
        self.sock = sock
        self.data = bytearray()

    def _more(self, what):
        chunk = self.sock.recv(65536)
        if not chunk:
            raise EOFError("closed " + what)
        self.data += chunk

    def read(self):
        """Returns (status, body) of the next response."""
        while b"\r\n\r\n" not in self.data:
            self._more("before the response head")
        end = self.data.index(b"\r\n\r\n")
        head = bytes(self.data[:end])
        del self.data[: end + 4]
        lines = head.decode("latin-1").split("\r\n")
        status = int(lines[0].split()[1])
        length = 0
        for line in lines[1:]:
            name, _, value = line.partition(":")
            if name.strip().lower() == "content-length":
                length = int(value.strip())
        while len(self.data) < length:
            self._more("in the body")
        body = bytes(self.data[:length])
        del self.data[:length]
        return status, body


def read_response(sock):
    """Reads one HTTP/1.1 response with a Content-Length body; returns (status, body)."""
    return Responses(sock).read()


def request(port, path="/text", method="GET", body=b"", ctx=None, session=None, close=True):
    sock = connect(port, ctx, session)
    head = f"{method} {path} HTTP/1.1\r\nHost: x\r\nContent-Length: {len(body)}\r\n"
    head += "Connection: close\r\n\r\n" if close else "\r\n"
    sock.sendall(head.encode() + body)
    status, payload = read_response(sock)
    return sock, status, payload


def fd_count(pid):
    total = 0
    for p in [pid] + children(pid):
        try:
            total += len(os.listdir(f"/proc/{p}/fd"))
        except OSError:
            pass
    return total


def children(pid):
    found = []
    try:
        for entry in os.listdir("/proc"):
            if entry.isdigit():
                try:
                    with open(f"/proc/{entry}/stat") as f:
                        ppid = int(f.read().rsplit(")", 1)[1].split()[1])
                except (OSError, ValueError, IndexError):
                    continue
                if ppid == pid:
                    found.append(int(entry))
                    found.extend(children(int(entry)))
    except OSError:
        pass
    return found


def reset(sock):
    try:
        sock.setsockopt(socket.SOL_SOCKET, socket.SO_LINGER, struct.pack("ii", 1, 0))
    except OSError:
        pass
    sock.close()


def client_hello():
    incoming, outgoing = ssl.MemoryBIO(), ssl.MemoryBIO()
    obj = context().wrap_bio(incoming, outgoing, server_hostname="localhost")
    try:
        obj.do_handshake()
    except ssl.SSLWantReadError:
        pass
    return outgoing.read()


def expect_closed(sock, within):
    sock.settimeout(within)
    try:
        while sock.recv(4096):
            pass
    except (ConnectionResetError, BrokenPipeError):
        pass
    except socket.timeout:
        raise AssertionError("the server kept a bad connection open")


# ---- scenarios ---------------------------------------------------------------


def plain_http(args):
    for _ in range(50):
        s = socket.create_connection((HOST, args.port))
        s.sendall(b"GET /text HTTP/1.1\r\nHost: x\r\n\r\n")
        expect_closed(s, 5)
        s.close()


def garbage(args):
    rng = random.Random(7)
    hello = client_hello()
    socks = []
    for i in range(200):
        s = socket.create_connection((HOST, args.port))
        payload = bytes(rng.getrandbits(8) for _ in range(rng.randint(1, 2048)))
        if i % 2:
            # a real ClientHello with corrupted bytes in it (an intact record
            # header leaves the server waiting: the handshake timeout closes it)
            cut = rng.randint(5, len(hello) - 17)
            payload = hello[:cut] + payload[:16] + hello[cut + 16:]
        s.sendall(payload)
        socks.append(s)
    for s in socks:
        expect_closed(s, args.timeout_s + 5)
        s.close()


def slow_handshake(args):
    hello = client_hello()
    socks = []
    for _ in range(200):
        s = socket.create_connection((HOST, args.port))
        s.sendall(hello[:10])
        socks.append(s)
    for s in socks:
        expect_closed(s, args.timeout_s + 5)
        s.close()


def abort_handshake(args):
    hello = client_hello()
    for i in range(500):
        s = socket.create_connection((HOST, args.port))
        s.sendall(hello)
        if i % 2:
            s.recv(1)  # let the server send its flight first
        reset(s)


def reset_mid_response(args):
    for i in range(100):
        s = connect(args.port)
        s.sendall(b"GET /big?kb=1024 HTTP/1.1\r\nHost: x\r\n\r\n")
        s.recv(1024 * (1 + i % 8))
        reset(s)


def slow_reader(args):
    s = connect(args.port)
    s.sendall(b"GET /big?kb=16384 HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
    time.sleep(3)
    status, body = read_response(s)
    assert status == 200 and len(body) == 16384 * 1024, (status, len(body))
    s.close()


def upload(args):
    body = os.urandom(900 * 1024)
    for _ in range(10):
        s, status, payload = request(args.port, "/size", "POST", body)
        assert status == 200 and payload == b'{"bytes":%d}' % len(body), (status, payload[:80])
        s.close()
    s, status, payload = request(args.port, "/echo", "POST", body[:300000])
    assert status == 200 and payload == body[:300000], status
    s.close()


def pipeline(args):
    s = connect(args.port)
    s.sendall(b"GET /text HTTP/1.1\r\nHost: x\r\n\r\nGET /json HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
    responses = Responses(s)
    first = responses.read()
    second = responses.read()
    assert first == (200, b"hello world"), first
    assert second[0] == 200 and b'"ok":true' in second[1], second
    # Connection: close on the second request: nothing follows its response
    assert responses.data == b"" and s.recv(1) == b"", responses.data[:80]
    s.close()


class _Received:
    """A socket-like view of bytes already received (Responses reads it)."""

    def __init__(self, data):
        self.data = bytes(data)

    def recv(self, size):
        chunk, self.data = self.data[:size], self.data[size:]
        return chunk


def request_with_finished(args):
    """The client's Finished and two pipelined requests in one TCP write
    (TLS 1.3): the requests are already there when the server's handshake
    ends. Both must be answered, also when a helper thread that ran the
    handshake hands the connection to the worker (PAM_TLS_OFFLOAD=handshake).
    OpenSSL 3.5 reads the handshake record by record, so the requests are
    still in the socket then and the worker reads them; records an SSL read
    ahead move with it."""
    ctx = context(["http/1.1"])
    ctx.minimum_version = ssl.TLSVersion.TLSv1_3
    for _ in range(50):
        raw = socket.create_connection((HOST, args.port), timeout=10)
        incoming, outgoing = ssl.MemoryBIO(), ssl.MemoryBIO()
        tls = ctx.wrap_bio(incoming, outgoing, server_hostname="localhost")
        while True:
            try:
                tls.do_handshake()
                break
            except ssl.SSLWantReadError:
                raw.sendall(outgoing.read())
                chunk = raw.recv(65536)
                if not chunk:
                    raise EOFError("closed in the handshake")
                incoming.write(chunk)
        # the Finished is still in `outgoing`: the requests go out with it
        tls.write(b"GET /text HTTP/1.1\r\nHost: x\r\n\r\nGET /json HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
        raw.sendall(outgoing.read())
        plain = bytearray()
        closed = False
        while not closed:
            chunk = raw.recv(65536)
            if not chunk:
                break
            incoming.write(chunk)
            try:
                while not closed:
                    data = tls.read(65536)
                    closed = data == b""  # the server's close_notify
                    plain += data
            except ssl.SSLWantReadError:
                pass
            except ssl.SSLZeroReturnError:
                closed = True
        raw.close()
        responses = Responses(_Received(plain))
        first = responses.read()
        second = responses.read()
        assert first == (200, b"hello world"), first
        assert second[0] == 200 and b'"ok":true' in second[1], second


def finish(sock):
    """Clean close (close_notify both ways): OpenSSL drops the session of a
    connection freed without one."""
    try:
        sock.unwrap().close()
    except (ssl.SSLError, OSError):
        sock.close()


def resumption(args):
    ctx = context(["http/1.1"])
    s, status, _ = request(args.port, ctx=ctx)  # the session tickets came before the response
    session = s.session
    finish(s)
    reused = 0
    for _ in range(args.workers * 20):
        s, status, _ = request(args.port, ctx=ctx, session=session)
        assert status == 200
        reused += 1 if s.session_reused else 0
        session = s.session
        finish(s)
    total = args.workers * 20
    # every reconnection resumes, whichever worker takes it
    assert reused == total, f"resumed {reused}/{total}"


def close_notify(args):
    for _ in range(50):
        s, status, _ = request(args.port, close=False)
        assert status == 200
        raw = s.unwrap()  # our close_notify; the server answers with its own
        raw.settimeout(5)
        assert raw.recv(1) == b""
        raw.close()


def half_close(args):
    for _ in range(50):
        s = connect(args.port)
        s.sendall(b"GET /text HTTP/1.1\r\nHost: x\r\n\r\n")
        s.shutdown(socket.SHUT_WR)  # TCP FIN without close_notify
        s.settimeout(5)
        try:
            while s.recv(4096):
                pass
        except (ssl.SSLError, ConnectionResetError, OSError):
            pass
        s.close()


def idle_keepalive(args):
    socks = []
    for _ in range(args.connections):
        s, status, _ = request(args.port, close=False)
        assert status == 200
        socks.append(s)
    # all of them still work
    for s in socks[:: max(1, len(socks) // 50)]:
        s.sendall(b"GET /text HTTP/1.1\r\nHost: x\r\n\r\n")
        assert read_response(s) == (200, b"hello world")
    for i, s in enumerate(socks):
        reset(s) if i % 2 else s.close()


SCENARIOS = {
    "plain-http": plain_http,
    "garbage": garbage,
    "slow-handshake": slow_handshake,
    "abort-handshake": abort_handshake,
    "reset-mid-response": reset_mid_response,
    "slow-reader": slow_reader,
    "upload": upload,
    "pipeline": pipeline,
    "request-with-finished": request_with_finished,
    "resumption": resumption,
    "close-notify": close_notify,
    "half-close": half_close,
    "idle-keepalive": idle_keepalive,
}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("scenario", choices=sorted(SCENARIOS))
    parser.add_argument("--port", type=int, required=True)
    parser.add_argument("--pid", type=int, required=True)
    parser.add_argument("--workers", type=int, default=1)
    parser.add_argument("--timeout-s", type=float, default=2)
    parser.add_argument("--connections", type=int, default=1000)
    args = parser.parse_args()
    # warm every worker, then take the descriptor baseline
    for _ in range(4 * args.workers):
        request(args.port)[0].close()
    time.sleep(0.5)
    baseline = fd_count(args.pid)
    started = time.monotonic()
    try:
        SCENARIOS[args.scenario](args)
        s, status, body = request(args.port)
        s.close()
        assert (status, body) == (200, b"hello world"), "server stopped answering"
        deadline = time.monotonic() + 15
        while fd_count(args.pid) > baseline + 8 and time.monotonic() < deadline:
            time.sleep(0.2)
        after = fd_count(args.pid)
        assert after <= baseline + 8, f"descriptors {baseline} -> {after}"
    except Exception as error:  # noqa: BLE001
        print(f"FAIL tls-{args.scenario}: {type(error).__name__}: {error}")
        return 1
    print(f"PASS tls-{args.scenario} ({time.monotonic() - started:.1f} s)")
    return 0


if __name__ == "__main__":
    sys.exit(main())
