"""Helpers of the C vs Rust `pam` benchmark (run.sh).

  python3 opsbench.py ops --bin BIN --app DIR --port P --workers N --cpus LIST [--nice N] [--reloads 3]
      `pam start server.php --workers N`: spawn to first 200, SIGHUP to the log
      line `activated worker generation N` (median of --reloads), SIGTERM to exit.
      Prints: ready_ms X reload_ms A B C stop_ms Y
  python3 opsbench.py tree PID
      Prints "RSS_KB PSS_KB" of the process tree rooted at PID.
  python3 opsbench.py size ROOT [--engine]
      Prints "name MB" lines: bin-pam, engine (libexec/pam-engine), share-icu and
      the server bundle (bin, libexec, lib, etc, share; mobile runtimes excluded),
      ELF files counted stripped.

Run with python3 (never through a shell). Only the PID this script spawned is
ever signalled.
"""

import argparse
import os
import re
import shutil
import signal
import socket
import statistics
import subprocess
import sys
import tempfile
import time


def children_map():
    kids = {}
    for name in os.listdir("/proc"):
        if not name.isdigit():
            continue
        try:
            with open("/proc/%s/stat" % name) as f:
                stat = f.read()
        except OSError:
            continue
        ppid = int(stat.rsplit(")", 1)[1].split()[1])
        kids.setdefault(ppid, []).append(int(name))
    return kids


def tree_pids(root):
    kids = children_map()
    out, todo = [], [root]
    while todo:
        pid = todo.pop()
        out.append(pid)
        todo.extend(kids.get(pid, []))
    return out


def tree_mem(root):
    rss = pss = 0
    for pid in tree_pids(root):
        try:
            with open("/proc/%d/smaps_rollup" % pid) as f:
                for line in f:
                    if line.startswith("Rss:"):
                        rss += int(line.split()[1])
                    elif line.startswith("Pss:"):
                        pss += int(line.split()[1])
        except OSError:
            pass
    return rss, pss


def http_ok(port, path="/"):
    try:
        with socket.create_connection(("127.0.0.1", port), timeout=0.5) as s:
            s.sendall(b"GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % path.encode())
            return s.recv(64).startswith(b"HTTP/1.1 200")
    except OSError:
        return False


def port_free(port):
    with socket.socket() as s:
        s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
        try:
            s.bind(("127.0.0.1", port))
            return True
        except OSError:
            return False


def log_count(path, pattern):
    try:
        with open(path, errors="replace") as f:
            return len(pattern.findall(f.read()))
    except OSError:
        return 0


def cmd_ops(args):
    deadline = time.monotonic() + 10
    while not port_free(args.port):
        if time.monotonic() > deadline:
            print("ops: port %d busy" % args.port, file=sys.stderr)
            return 1
        time.sleep(0.1)
    log = os.path.join(tempfile.mkdtemp(prefix="pam-ops."), "server.log")
    env = dict(os.environ, PAM_PORT=str(args.port), NO_COLOR="1")
    env.pop("PAM_WORKERS", None)
    argv = ["taskset", "-c", args.cpus, "nice", "-n", str(args.nice), args.bin, "start", "server.php",
            "--workers", str(args.workers)]
    activated = re.compile(r"activated worker generation \d+")
    with open(log, "wb") as out:
        t0 = time.monotonic()
        proc = subprocess.Popen(argv, cwd=args.app, env=env, stdout=out, stderr=subprocess.STDOUT,
                                stdin=subprocess.DEVNULL)
    try:
        ready = None
        while time.monotonic() - t0 < 15:
            if http_ok(args.port):
                ready = (time.monotonic() - t0) * 1000
                break
            if proc.poll() is not None:
                break
            time.sleep(0.001)
        if ready is None:
            print("ops: server did not answer 200 (log %s)" % log, file=sys.stderr)
            return 1
        # every worker up before the reloads
        settle = time.monotonic() + 1.0
        while time.monotonic() < settle:
            time.sleep(0.05)
        reloads = []
        for _ in range(args.reloads):
            before = log_count(log, activated)
            t = time.monotonic()
            proc.send_signal(signal.SIGHUP)
            done = None
            while time.monotonic() - t < 10:
                if log_count(log, activated) > before:
                    done = (time.monotonic() - t) * 1000
                    break
                time.sleep(0.0005)
            reloads.append(done)
            time.sleep(0.5)
        t = time.monotonic()
        proc.send_signal(signal.SIGTERM)
        try:
            proc.wait(timeout=15)
            stop = (time.monotonic() - t) * 1000
        except subprocess.TimeoutExpired:
            stop = None
        fmt = lambda v: "-" if v is None else "%.1f" % v  # noqa: E731
        print("ready_ms %.1f reload_ms %s stop_ms %s" % (ready, " ".join(fmt(r) for r in reloads), fmt(stop)))
        return 0
    finally:
        if proc.poll() is None:
            proc.kill()
            proc.wait()


def cmd_tree(args):
    rss, pss = tree_mem(args.pid)
    print("%d %d" % (rss, pss))
    return 0


def is_elf(path):
    try:
        with open(path, "rb") as f:
            return f.read(4) == b"\x7fELF"
    except OSError:
        return False


def stripped_size(path, scratch):
    if not is_elf(path):
        return os.path.getsize(path)
    out = os.path.join(scratch, "s")
    if subprocess.run(["strip", "-o", out, path], stderr=subprocess.DEVNULL).returncode != 0:
        return os.path.getsize(path)
    size = os.path.getsize(out)
    os.unlink(out)
    return size


def tree_size(path, scratch, skip):
    total = 0
    if os.path.isfile(path):
        return stripped_size(path, scratch)
    for root, dirs, files in os.walk(path, followlinks=True):
        rel = os.path.relpath(root, path)
        dirs[:] = [d for d in dirs if not skip(os.path.normpath(os.path.join(rel, d)))]
        for name in files:
            full = os.path.join(root, name)
            if os.path.isfile(full):
                total += stripped_size(full, scratch)
    return total


def cmd_size(args):
    root = os.path.realpath(args.root)
    scratch = tempfile.mkdtemp(prefix="pam-size.")
    mb = lambda b: "%.2f" % (b / 1e6)  # noqa: E731
    try:
        out = []
        pam = os.path.join(root, "bin", "pam")
        out.append(("bin-pam", stripped_size(os.path.realpath(pam), scratch)))
        engine = os.path.join(root, "libexec", "pam-engine")
        if os.path.exists(engine):
            out.append(("engine", stripped_size(engine, scratch)))
        icu = os.path.join(root, "share", "pam", "icu")
        if os.path.isdir(icu):
            out.append(("share-icu", tree_size(icu, scratch, lambda rel: False)))

        def mobile(rel):
            # share/pam/native and every directory under share/pam/runtime are mobile/desktop runtimes
            parts = rel.split(os.sep)
            return parts[:2] == ["pam", "native"] or (len(parts) >= 3 and parts[:2] == ["pam", "runtime"])

        bundle = 0
        for part in ("bin", "libexec", "lib", "etc"):
            p = os.path.join(root, part)
            if os.path.exists(p):
                bundle += tree_size(p, scratch, lambda rel: False)
        share = os.path.join(root, "share")
        if os.path.isdir(share):
            bundle += tree_size(share, scratch, mobile)
        out.append(("bundle", bundle))
        for name, size in out:
            print(name, mb(size))
        return 0
    finally:
        shutil.rmtree(scratch, ignore_errors=True)


def main():
    p = argparse.ArgumentParser()
    sub = p.add_subparsers(dest="cmd", required=True)
    o = sub.add_parser("ops")
    o.add_argument("--bin", required=True)
    o.add_argument("--app", required=True)
    o.add_argument("--port", type=int, required=True)
    o.add_argument("--workers", type=int, default=4)
    o.add_argument("--cpus", default="1-4,6-9")
    o.add_argument("--nice", type=int, default=0)
    o.add_argument("--reloads", type=int, default=3)
    t = sub.add_parser("tree")
    t.add_argument("pid", type=int)
    s = sub.add_parser("size")
    s.add_argument("root")
    args = p.parse_args()
    return {"ops": cmd_ops, "tree": cmd_tree, "size": cmd_size}[args.cmd](args)


if __name__ == "__main__":
    sys.exit(main())
