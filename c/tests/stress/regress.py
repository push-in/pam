#!/usr/bin/env python3
"""Targeted regression checks for bugs the stress suite found (stdlib only).

    regress.py PORT [--only NAME[,NAME]]

The server must run tests/stress/server.php with
STRESS_HEADER_TIMEOUT_MS=2000 and STRESS_REQUEST_TIMEOUT_MS=3000.
Prints one PASS/FAIL line per check and a final verdict.
"""
import os
import signal
import socket
import struct
import sys
import time

HOST = "127.0.0.1"


def connect(port, timeout=5.0, rcvbuf=None):
    s = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    if rcvbuf:
        # before connect(): the window scale is negotiated from it
        s.setsockopt(socket.SOL_SOCKET, socket.SO_RCVBUF, rcvbuf)
    s.settimeout(timeout)
    s.connect((HOST, port))
    s.setsockopt(socket.IPPROTO_TCP, socket.TCP_NODELAY, 1)
    return s


def read_until_close(s, deadline_s):
    s.settimeout(0.2)
    data = bytearray()
    end = time.monotonic() + deadline_s
    while time.monotonic() < end:
        try:
            chunk = s.recv(65536)
        except socket.timeout:
            continue
        except ConnectionResetError:
            return bytes(data), True
        if not chunk:
            return bytes(data), True
        data += chunk
    return bytes(data), False


def parse_responses(data):
    """Count complete HTTP/1.1 responses (content-length or chunked)."""
    count, at, bodies = 0, 0, []
    while True:
        end = data.find(b"\r\n\r\n", at)
        if end < 0:
            break
        head = data[at:end].decode("latin1").lower()
        at = end + 4
        length = None
        chunked = False
        for line in head.split("\r\n")[1:]:
            name, _, value = line.partition(":")
            if name.strip() == "content-length":
                length = int(value.strip())
            if name.strip() == "transfer-encoding" and "chunked" in value:
                chunked = True
        if chunked:
            body = bytearray()
            while True:
                line_end = data.find(b"\r\n", at)
                if line_end < 0:
                    return count, bodies
                size = int(data[at:line_end].split(b";")[0], 16)
                if line_end + 2 + size + 2 > len(data):
                    return count, bodies
                body += data[line_end + 2:line_end + 2 + size]
                at = line_end + 2 + size + 2
                if size == 0:
                    break
            bodies.append(bytes(body))
        else:
            length = length or 0
            if at + length > len(data):
                break
            bodies.append(data[at:at + length])
            at += length
        count += 1
    return count, bodies


def check_pipeline_burst(port):
    """600 pipelined requests written at once must all be answered."""
    n = 600
    s = connect(port)
    s.sendall(b"GET /text HTTP/1.1\r\nhost: x\r\n\r\n" * n)
    s.settimeout(0.5)
    data = bytearray()
    end = time.monotonic() + 8
    while time.monotonic() < end:
        try:
            chunk = s.recv(65536)
        except socket.timeout:
            if parse_responses(bytes(data))[0] >= n:
                break
            continue
        if not chunk:
            break
        data += chunk
    s.close()
    got = parse_responses(bytes(data))[0]
    return got == n, f"responses={got}/{n}"


def check_big_post_one_write(port):
    """A 200 KiB body sent in one write must be read completely (no stall)."""
    body = b"a" * (200 * 1024)
    s = connect(port)
    t0 = time.monotonic()
    s.sendall(b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: %d\r\n\r\n" % len(body) + body)
    s.settimeout(0.2)
    data = bytearray()
    while time.monotonic() - t0 < 6 and parse_responses(bytes(data))[0] < 1:
        try:
            chunk = s.recv(65536)
        except socket.timeout:
            continue
        if not chunk:
            break
        data += chunk
    s.close()
    count, bodies = parse_responses(bytes(data))
    ok = count == 1 and bodies[0] == b'{"bytes":204800}'
    return ok, f"seconds={time.monotonic() - t0:.2f} body={bodies[0][:40] if bodies else None}"


def check_chunked_post_one_write(port):
    """A 200 KiB chunked body sent in one write must be read completely."""
    payload = b"".join(b"1000\r\n" + b"b" * 4096 + b"\r\n" for _ in range(50)) + b"0\r\n\r\n"
    s = connect(port)
    t0 = time.monotonic()
    s.sendall(b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: chunked\r\n\r\n" + payload)
    s.settimeout(0.2)
    data = bytearray()
    while time.monotonic() - t0 < 6 and parse_responses(bytes(data))[0] < 1:
        try:
            chunk = s.recv(65536)
        except socket.timeout:
            continue
        if not chunk:
            break
        data += chunk
    s.close()
    count, bodies = parse_responses(bytes(data))
    ok = count == 1 and bodies[0] == b'{"bytes":204800}'
    return ok, f"seconds={time.monotonic() - t0:.2f} body={bodies[0][:40] if bodies else None}"


def check_slowloris_header_deadline(port):
    """A header trickled one byte per 0.5 s must be cut by the 2 s header timeout."""
    s = connect(port)
    t0 = time.monotonic()
    s.sendall(b"GET /text HTTP/1.1\r\n")
    s.settimeout(0.05)
    cut = None
    for i in range(16):  # up to 8 s
        try:
            s.sendall(b"x")
        except OSError:
            cut = time.monotonic() - t0
            break
        try:
            chunk = s.recv(4096)
            if chunk is not None:
                cut = time.monotonic() - t0
                break
        except socket.timeout:
            pass
        except OSError:
            cut = time.monotonic() - t0
            break
        time.sleep(0.45)
    s.close()
    return cut is not None and cut < 4.0, f"cut_after={cut if cut is None else round(cut, 2)}s"


def check_slow_body_deadline(port):
    """A body trickled one byte per 0.5 s must be cut by the 3 s request timeout."""
    s = connect(port)
    t0 = time.monotonic()
    s.sendall(b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 100\r\n\r\n")
    s.settimeout(0.05)
    cut = None
    for i in range(20):  # up to 10 s
        try:
            s.sendall(b"z")
        except OSError:
            cut = time.monotonic() - t0
            break
        try:
            chunk = s.recv(4096)
            cut = time.monotonic() - t0
            break
        except socket.timeout:
            pass
        except OSError:
            cut = time.monotonic() - t0
            break
        time.sleep(0.45)
    s.close()
    return cut is not None and cut < 5.0, f"cut_after={cut if cut is None else round(cut, 2)}s"


def get(port, path, timeout=5.0):
    s = connect(port, timeout)
    s.sendall(b"GET " + path.encode() + b" HTTP/1.1\r\nhost: x\r\nconnection: close\r\n\r\n")
    data, _ = read_until_close(s, timeout)
    s.close()
    return data


def check_many_parts(port):
    """Complete responses with 1..100 body parts must arrive whole."""
    bad = []
    for n in (1, 5, 22, 23, 24, 30, 63, 64, 65, 100):
        data = get(port, f"/fiberparts?n={n}")
        count, bodies = parse_responses(data)
        expected = b"".join(b"p%d\n" % i for i in range(n))
        if count != 1 or bodies[0] != expected:
            bad.append(n)
    return not bad, f"failed_part_counts={bad}"


def check_bare_lf_in_header(port):
    """A bare LF inside a header line (smuggling vector) must be rejected."""
    s = connect(port)
    s.sendall(b"POST /size HTTP/1.1\r\nhost: x\r\nx-a: 1\ncontent-length: 5\r\n\r\nhello")
    data, _ = read_until_close(s, 3)
    s.close()
    status = data.split(b" ", 2)[1] if data.startswith(b"HTTP/1.1 ") else b"none"
    return status == b"400", f"status={status.decode()}"


def _large_head(bare_lf_at=None):
    """A 100-header head over 8 KiB (the stress server's maxHeaders) for /headers."""
    lines = [b"GET /headers HTTP/1.1", b"host: x"]
    lines += [b"x-h-%02d: %s" % (i, (b"v%02d-" % i) * 20) for i in range(98)]
    lines.append(b"connection: close")
    head = b"\r\n".join(lines) + b"\r\n\r\n"
    if bare_lf_at is not None:
        # drop the CR of one line end: a bare LF the server must refuse
        cr = head.index(b"\r\n", bare_lf_at)
        head = head[:cr] + head[cr + 1:]
    expected = b"".join(line + b"\n" for line in lines[1:])  # what /headers answers
    return head, expected


def _send_in_pieces(port, data, cuts):
    """Sends data in separate writes (one recv each on the server) cut at `cuts`."""
    s = connect(port)
    at = 0
    for cut in list(cuts) + [len(data)]:
        if cut > at:
            s.sendall(data[at:cut])
            at = cut
            time.sleep(0.02)
    answer, _ = read_until_close(s, 3)
    s.close()
    return answer


def check_large_head_split(port):
    """A 100-header head is parsed the same whole and cut between reads at any
    point of its "\r\n\r\n" (the head end scan resumes 3 bytes back), and a
    bare LF is refused wherever the read that brings it starts."""
    head, expected = _large_head()
    if len(head) < 8192:
        return False, f"head_bytes={len(head)}"
    end = len(head) - 4
    bad = []
    for name, cuts in [("whole", [])] + [(f"cut@end+{k}", [end + k]) for k in range(5)] + [
            ("cut@end+1,+2,+3", [end + 1, end + 2, end + 3]), ("cut@half,end+2", [len(head) // 2, end + 2])]:
        answer = _send_in_pieces(port, head, cuts)
        count, bodies = parse_responses(answer)
        if not answer.startswith(b"HTTP/1.1 200 ") or count != 1 or bodies[0] != expected:
            bad.append(name)
    for line_end in (len(head) // 2, end - 2):
        refused, _ = _large_head(bare_lf_at=line_end)
        lf = refused.index(b"\n", line_end)
        for cut in (lf - 2, lf - 1, lf, lf + 1):
            answer = _send_in_pieces(port, refused, [cut])
            if not answer.startswith(b"HTTP/1.1 400 "):
                bad.append(f"bare-lf@{lf}/cut@{cut}:{answer[:12]!r}")
    return not bad, f"head_bytes={len(head)} failed={bad}"


def check_ctl_in_header_value(port):
    """Control bytes (bare CR, DEL, ...) in a header value must be rejected,
    wherever they sit in a value of any length and whatever header follows;
    a HTAB inside a value is valid."""
    long = b"v" * 40
    cases = [(b"a\rb", b"400"), (b"a\x7fb", b"400"), (b"a\x01b", b"400"),
             (long[:13] + b"\x1f" + long[14:], b"400"), (long[:39] + b"\x00", b"400"),
             (long[:8] + b"\t" + long[9:], b"200"), (b"a\tb\x7f" + long, b"400")]
    bad = []
    for value, expected in cases:
        for after in (b"", b"x-b: 2\r\n"):  # last header, or one more valid header after it
            s = connect(port)
            s.sendall(b"GET /text HTTP/1.1\r\nhost: x\r\nx-a: " + value + b"\r\n" + after +
                      b"connection: close\r\n\r\n")
            data, _ = read_until_close(s, 3)
            s.close()
            status = data.split(b" ", 2)[1] if data.startswith(b"HTTP/1.1 ") else b"none"
            if status != expected:
                bad.append(f"{value[:16]!r}+{after!r}:{status.decode()}")
    return not bad, f"cases={len(cases) * 2} failed={bad}"


def check_stream_reset(port):
    """Clients resetting mid-stream (RST) must not crash the server."""
    for i in range(40):
        s = connect(port, rcvbuf=4096)
        s.sendall(b"GET /stream?n=200&kb=64 HTTP/1.1\r\nhost: x\r\n\r\n")
        try:
            s.recv(1000 + i * 1000)
        except OSError:
            pass
        time.sleep(0.002 * (i % 5))
        s.setsockopt(socket.SOL_SOCKET, socket.SO_LINGER, struct.pack("ii", 1, 0))
        s.close()
    time.sleep(0.5)
    data = get(port, "/text")
    return data.endswith(b"hello world"), "server answered after 40 resets"


def probe():
    """Loop counters of the server (stress builds with PAMC_PROBE_FILE)."""
    pid, path = os.environ.get("STRESS_PID"), os.environ.get("PAMC_PROBE_FILE")
    if not pid or not path or not os.path.exists(path):
        return None  # no probe in this server: SIGUSR2 would terminate it
    before = os.path.getsize(path) if os.path.exists(path) else 0
    os.kill(int(pid), signal.SIGUSR2)
    for _ in range(50):
        time.sleep(0.02)
        if os.path.exists(path) and os.path.getsize(path) > before:
            break
    with open(path) as f:
        line = f.readlines()[-1]
    return dict((k, int(v)) for k, v in (field.split("=") for field in line.split()))


def stalled_reader(port, path, full_size):
    s = connect(port, timeout=10, rcvbuf=8192)
    s.sendall(b"GET " + path.encode() + b" HTTP/1.1\r\nhost: x\r\n\r\n")
    time.sleep(6)  # never read for twice the 3 s timeout
    stats = probe()
    data, closed = read_until_close(s, 8)
    s.close()
    held = None if stats is None else (stats["connections"], stats["live"])
    ok = closed and len(data) < full_size and (stats is None or held == (0, 0))
    return ok, f"received={len(data)} of {full_size} closed={closed} (connections, live) after 6 s idle={held}"


def check_stalled_reader_complete(port):
    """A client that stops reading a complete response is cut (write stall)."""
    return stalled_reader(port, "/big?kb=16384", 16 << 20)


def check_stalled_reader_stream(port):
    """A client that stops reading a stream is cut by the request deadline."""
    return stalled_reader(port, "/stream?n=256&kb=64", 16 << 20)


def server_cpu_seconds():
    pid = os.environ.get("STRESS_PID")
    if not pid:
        return None
    with open(f"/proc/{pid}/stat") as f:
        fields = f.read().rsplit(")", 1)[1].split()
    return (int(fields[11]) + int(fields[12])) / os.sysconf("SC_CLK_TCK")


def check_chunked_trickle_cpu(port):
    """A chunked body of 1-byte chunks sent in small writes must not cost
    quadratic CPU (the chunked framing is re-validated on every read)."""
    body_bytes = 300 * 1024
    wire = b"1\r\nz\r\n" * body_bytes + b"0\r\n\r\n"
    cpu0 = server_cpu_seconds()
    s = connect(port, timeout=30)
    t0 = time.monotonic()
    s.sendall(b"POST /size HTTP/1.1\r\nhost: x\r\ntransfer-encoding: chunked\r\n\r\n")
    for at in range(0, len(wire), 1024):
        s.sendall(wire[at:at + 1024])
        if at % (64 * 1024) == 0:
            time.sleep(0.001)
    s.settimeout(0.2)
    data = bytearray()
    while time.monotonic() - t0 < 25 and parse_responses(bytes(data))[0] < 1:
        try:
            chunk = s.recv(65536)
        except socket.timeout:
            continue
        if not chunk:
            break
        data += chunk
    s.close()
    count, bodies = parse_responses(bytes(data))
    cpu = None if cpu0 is None else server_cpu_seconds() - cpu0
    ok = count == 1 and bodies[0] == b'{"bytes":%d}' % body_bytes and (cpu is None or cpu < 2.0)
    return ok, f"wire_bytes={len(wire)} server_cpu_s={cpu} wall_s={time.monotonic() - t0:.2f}"


def check_half_close_answers(port):
    """Pipelined requests followed by a FIN (shutdown SHUT_WR) are all
    answered. (A request suspended in PHP when the FIN arrives is cancelled,
    like a disconnect: EOF cannot tell a half-close from a close; the Rust
    reference does the same.)"""
    s = connect(port)
    s.sendall(b"GET /text HTTP/1.1\r\nhost: x\r\n\r\n" * 2 + b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 2\r\n\r\nok")
    s.shutdown(socket.SHUT_WR)
    data, closed = read_until_close(s, 5)
    s.close()
    count = parse_responses(data)[0]
    return count == 3 and closed, f"responses={count}/3 closed={closed}"


def check_fin_mid_body_closes(port):
    """Half a body then a FIN: the server closes at once (nothing can complete it)."""
    s = connect(port)
    t0 = time.monotonic()
    s.sendall(b"POST /size HTTP/1.1\r\nhost: x\r\ncontent-length: 100\r\n\r\nhalf")
    s.shutdown(socket.SHUT_WR)
    data, closed = read_until_close(s, 5)
    s.close()
    took = time.monotonic() - t0
    return closed and took < 1.0, f"closed={closed} after={took:.2f}s answer={data[:12]!r}"


CHECKS = [
    check_pipeline_burst,
    check_big_post_one_write,
    check_chunked_post_one_write,
    check_chunked_trickle_cpu,
    check_slowloris_header_deadline,
    check_slow_body_deadline,
    check_many_parts,
    check_bare_lf_in_header,
    check_large_head_split,
    check_ctl_in_header_value,
    check_stream_reset,
    check_half_close_answers,
    check_fin_mid_body_closes,
    check_stalled_reader_complete,
    check_stalled_reader_stream,
]


def main():
    port = int(sys.argv[1])
    only = None
    if len(sys.argv) > 3 and sys.argv[2] == "--only":
        only = set(sys.argv[3].split(","))
    failed = 0
    for check in CHECKS:
        name = check.__name__[len("check_"):]
        if only and name not in only:
            continue
        try:
            ok, detail = check(port)
        except Exception as error:  # a crash of the server shows up here
            ok, detail = False, f"exception {type(error).__name__}: {error}"
        print(f"{'PASS' if ok else 'FAIL'} regress:{name} {detail}", flush=True)
        failed += 0 if ok else 1
    print(f"{'PASS' if failed == 0 else 'FAIL'} regress failed={failed}")
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
