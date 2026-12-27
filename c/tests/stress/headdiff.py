#!/usr/bin/env python3
"""Differential check of the HTTP/1 head parser between two servers (stdlib only).

    headdiff.py PORT PORT_REF [--iterations N] [--seed S]

Both servers run tests/stress/server.php (run-headdiff.sh starts them: the
build under test and a reference binary, usually the last release or a build
of `main`). Every generated head (valid ones and ones broken by bare LF, bare
CR, NUL, obs-fold, non-token names, missing colons, header counts around
maxHeaders, ...) goes to both, cut between writes at the same points, and the
two answers must match byte for byte once Date, request ids, traceparent and
Server-Timing are masked. /headers answers with the headers PHP got, so an
accepted head compares the fields PHP got too. Ends with "PASS|FAIL headdiff".
"""
import argparse
import random
import re
import socket
import sys
import time

HOST = "127.0.0.1"

NON_TOKEN = b"(),/:;<=>?@[\\]{}\" \t\x00\x7f\x80"
CONTROL = b"\r\n\x00\x01\x1f\x7f"
VALUE_EXTRA = b"\t\x80\xff\"=;,/:"  # valid in a field value


def defect(rng, lines, ends):
    """Breaks one spot of a clean head (or leaves it alone)."""
    i = rng.randrange(3, len(lines)) if len(lines) > 3 else None
    kind = rng.randrange(12)
    if kind == 0 or i is None:
        lines[0] = rng.choice([b"G(T /headers HTTP/1.1", b" /headers HTTP/1.1", b"GET /headers HTTP/2.0",
                               b"GET /headers HTTP/1.1 ", b"GET  /headers HTTP/1.1", b"GET /a\x7fb HTTP/1.1",
                               b"GET /headers HTTP/1.0", b"get /headers HTTP/1.1"])
    elif kind == 1:
        ends[i] = rng.choice([b"\n", b"\r", b"\r\r\n", b"\n\r"])
    elif kind == 2:
        name, _, value = lines[i].partition(b": ")
        at = rng.randrange(len(value) + 1)
        lines[i] = name + b": " + value[:at] + bytes([rng.choice(CONTROL)]) + value[at:]
    elif kind == 3:
        name, _, value = lines[i].partition(b": ")
        at = rng.randrange(len(name) + 1)
        lines[i] = name[:at] + bytes([rng.choice(NON_TOKEN)]) + name[at:] + b": " + value
    elif kind == 4:
        lines[i] = lines[i].replace(b": ", rng.choice([b" ", b"", b" : ", b"\t:"]), 1)
    elif kind == 5:
        lines[i] = rng.choice([b" ", b"\t"]) + lines[i]  # obs-fold
    elif kind == 6:
        lines[i] = b": " + lines[i].partition(b": ")[2]  # empty name
    elif kind == 7:
        name, _, value = lines[i].partition(b": ")
        lines[i] = name + b":" + rng.choice([b"", b"\t", b"   "]) + value + rng.choice([b"", b" ", b"\t"])  # valid
    elif kind == 8:
        name, _, value = lines[i].partition(b": ")
        lines[i] = name + b": " + value + bytes([rng.choice(VALUE_EXTRA)])  # valid
    # 9..11: unchanged


def generate(rng):
    lines = [b"GET /headers HTTP/1.1", b"host: x", b"connection: close"]
    count = rng.choice([rng.randrange(0, 20), rng.randrange(0, 20), rng.randrange(94, 100)])
    lines += [b"x-%d: %s" % (rng.randrange(1000), b"v" * rng.randrange(0, 60)) for _ in range(count)]
    if rng.random() < 0.05:
        lines += [b"Content-Length: %d" % rng.randrange(3), b"Transfer-Encoding: chunked"][:rng.randrange(1, 3)]
    ends = [b"\r\n"] * len(lines)
    if rng.random() < 0.6:
        defect(rng, lines, ends)
    head = b"".join(line + end for line, end in zip(lines, ends))
    head += b"\r\n" if rng.random() < 0.98 else b""
    cuts = sorted(rng.sample(range(1, len(head)), min(rng.randrange(0, 4), len(head) - 1)))
    return head, cuts


def exchange(port, data, cuts):
    s = socket.create_connection((HOST, port), timeout=5)
    s.setsockopt(socket.IPPROTO_TCP, socket.TCP_NODELAY, 1)
    chunks = []
    try:
        at = 0
        for cut in cuts + [len(data)]:
            s.sendall(data[at:cut])
            at = cut
            if cut < len(data):
                time.sleep(0.005)
        s.shutdown(socket.SHUT_WR)
        while True:
            chunk = s.recv(65536)
            if not chunk:
                break
            chunks.append(chunk)
    except socket.timeout:
        chunks.append(b"<TIMEOUT>")
    except OSError:
        chunks.append(b"<RESET>")
    finally:
        s.close()
    return normalize(b"".join(chunks))


def normalize(data):
    data = re.sub(rb"(?im)^date: [^\r\n]*", b"date: <DATE>", data)
    data = re.sub(rb"(?im)^x-request-id: [^\r\n]*", b"x-request-id: <ID>", data)
    data = re.sub(rb"(?im)^traceparent: [^\r\n]*", b"traceparent: <TP>", data)
    return re.sub(rb"(?im)^server-timing: [^\r\n]*", b"server-timing: <N>", data)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("port", type=int)
    parser.add_argument("ref_port", type=int)
    parser.add_argument("--iterations", type=int, default=3000)
    parser.add_argument("--seed", type=int, default=1)
    args = parser.parse_args()
    rng = random.Random(args.seed)
    statuses, differences = {}, 0
    for i in range(args.iterations):
        head, cuts = generate(rng)
        answer = exchange(args.port, head, cuts)
        reference = exchange(args.ref_port, head, cuts)
        status = answer[9:12].decode("latin-1") if answer.startswith(b"HTTP/1.") else answer[:9].decode("latin-1")
        statuses[status] = statuses.get(status, 0) + 1
        if answer != reference:
            differences += 1
            if differences <= 5:
                print(f"case {i} cuts={cuts} length={len(head)} head={head[:300]!r}\n  got {answer[:300]!r}\n  ref {reference[:300]!r}",
                      file=sys.stderr)
    summary = " ".join(f"{k}={v}" for k, v in sorted(statuses.items()))
    print(f"{'PASS' if differences == 0 else 'FAIL'} headdiff iterations={args.iterations} seed={args.seed} "
          f"differences={differences} {summary}")
    return 0 if differences == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
