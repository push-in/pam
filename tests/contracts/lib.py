"""Shared helpers of the black-box contract suite (stdlib only).

Ported from the deleted Rust integration tests (tests/{server,page_cache,
cluster,cli}.rs on feat/rustless-cli). Every server is started by this suite
in its own session (start_new_session=True) and is stopped by its exact PID;
only a process group this suite created itself is ever signalled as a group.
"""

import hashlib
import json
import os
import random
import re
import shutil
import signal
import socket
import subprocess
import tempfile
import threading
import time

REPO = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
BIN = os.environ.get("PAM_BIN", "")
# Filled by run.py: a temp root holding tests/fixtures (a copy) and
# compat/composer-smoke/vendor (installed from the repo's composer.lock).
WORKSPACE = {"root": None, "vendor": False, "vendor_error": ""}
TESTS = []


class Skip(Exception):
    pass


class Gap(Exception):
    """The C core explicitly refuses a feature the Rust test relied on."""


class Context:
    def __init__(self):
        self.gaps = []
        self.cleanups = []

    def gap(self, message):
        self.gaps.append(message)

    def defer(self, function):
        self.cleanups.append(function)


def test(function):
    TESTS.append((function.__module__, function.__name__, function))
    return function


# --------------------------------------------------------------------------
# Paths


def fixture(name):
    return os.path.join(WORKSPACE["root"], "tests", "fixtures", name)


def require_vendor():
    if not WORKSPACE["vendor"]:
        raise Skip("tests/fixtures/server.php needs compat/composer-smoke/vendor: " + WORKSPACE["vendor_error"])


def temporary_path(name):
    return os.path.join(tempfile.gettempdir(), "pam-%s-%d-%d" % (name, os.getpid(), time.time_ns()))


def remove(path):
    if path is None:
        return
    if os.path.isdir(path) and not os.path.islink(path):
        shutil.rmtree(path, ignore_errors=True)
    else:
        try:
            os.remove(path)
        except OSError:
            pass


# --------------------------------------------------------------------------
# Processes

_HANDED_OUT = set()
_PORT_LOCK = threading.Lock()


def free_port():
    """A free port outside the ephemeral range, never handed out twice."""
    with _PORT_LOCK:
        while True:
            port = random.randint(20000, 31999)
            if port in _HANDED_OUT:
                continue
            probe = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
            try:
                probe.bind(("127.0.0.1", port))
            except OSError:
                continue
            finally:
                probe.close()
            _HANDED_OUT.add(port)
            return port


def _process_state(pid):
    try:
        with open("/proc/%d/stat" % pid) as handle:
            stat = handle.read()
    except OSError:
        return None
    return stat[stat.rfind(")") + 2:].split()[0]


def process_is_running(pid):
    state = _process_state(pid)
    return state is not None and state != "Z"


def proc_children(pid):
    try:
        with open("/proc/%d/task/%d/children" % (pid, pid)) as handle:
            return [int(value) for value in handle.read().split()]
    except OSError:
        return []


class Proc:
    """A PAM process started by this suite in a new session of its own."""

    def __init__(self, argv, env=None, cwd=None, log_name="pam", pass_fds=()):
        self.log_path = temporary_path(log_name + ".log")
        self.log = open(self.log_path, "wb")
        full_env = dict(os.environ)
        full_env.update({"NO_COLOR": "1", "PAM_COLOR": "never"})
        for name, value in (env or {}).items():
            if value is None:
                full_env.pop(name, None)
            else:
                full_env[name] = value
        self.popen = subprocess.Popen(
            argv,
            env=full_env,
            cwd=cwd or WORKSPACE["root"],
            stdin=subprocess.DEVNULL,
            stdout=self.log,
            stderr=subprocess.STDOUT,
            start_new_session=True,
            pass_fds=pass_fds,
        )
        self.pid = self.popen.pid
        self.pgid = os.getpgid(self.pid)
        assert self.pgid == self.pid, "the server must lead its own group"
        self.stopped = False

    def exited(self):
        return self.popen.poll() is not None

    def signal(self, number):
        os.kill(self.pid, number)

    def log_tail(self, size=2000):
        try:
            with open(self.log_path, "rb") as handle:
                data = handle.read()
        except OSError:
            return ""
        return data[-size:].decode("utf-8", "replace")

    def stop(self, timeout=2.0):
        """SIGTERM the exact PID, SIGKILL it after `timeout`; returns True when
        it exited on SIGTERM. Then reaps anything left in the group this suite
        created for it (workers of a killed master)."""
        graceful = True
        if self.popen.poll() is None:
            try:
                os.kill(self.pid, signal.SIGTERM)
            except ProcessLookupError:
                pass
            try:
                self.popen.wait(timeout)
            except subprocess.TimeoutExpired:
                graceful = False
                try:
                    os.kill(self.pid, signal.SIGKILL)
                except ProcessLookupError:
                    pass
                self.popen.wait(5)
        self._reap_group()
        if not self.stopped:
            self.stopped = True
            self.log.close()
        return graceful

    def _reap_group(self):
        # Only the group created for this server (start_new_session=True).
        if self.pgid != self.pid or self.pgid <= 1:
            return
        for _ in range(50):
            try:
                os.killpg(self.pgid, signal.SIGKILL)
            except ProcessLookupError:
                return
            except PermissionError:
                return
            time.sleep(0.02)

    def cleanup(self):
        self.stop()
        remove(self.log_path)


def run_pam(arguments, env=None, cwd=None, stdin=None, timeout=60):
    full_env = dict(os.environ)
    for name, value in (env or {}).items():
        if value is None:
            full_env.pop(name, None)
        else:
            full_env[name] = value
    process = subprocess.Popen(
        [BIN] + list(arguments),
        env=full_env,
        cwd=cwd,
        stdin=subprocess.PIPE if stdin is not None else subprocess.DEVNULL,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
        start_new_session=True,
    )
    try:
        stdout, stderr = process.communicate(stdin.encode() if stdin is not None else None, timeout=timeout)
    except subprocess.TimeoutExpired:
        os.kill(process.pid, signal.SIGKILL)
        stdout, stderr = process.communicate()
        try:
            os.killpg(process.pid, signal.SIGKILL)
        except (ProcessLookupError, PermissionError):
            pass
        raise AssertionError(
            "pam %s did not exit within %ss: stdout=%s stderr=%s"
            % (arguments, timeout, stdout[-500:], stderr[-500:])
        )
    return process.returncode, stdout, stderr


def c_core_refused(stderr):
    text = stderr.decode("utf-8", "replace") if isinstance(stderr, bytes) else stderr
    return "not available in the C core" in text


# --------------------------------------------------------------------------
# HTTP over raw sockets


def connect(port, timeout=30.0):
    stream = socket.create_connection(("127.0.0.1", port), timeout=timeout)
    stream.settimeout(timeout)
    return stream


def read_to_end(stream):
    chunks = []
    while True:
        data = stream.recv(65536)
        if not data:
            break
        chunks.append(data)
    return b"".join(chunks)


def raw_request(port, request, timeout=30.0):
    """Sends `request` (str or bytes) and reads until the server closes."""
    data = request.encode("latin-1") if isinstance(request, str) else request
    stream = connect(port, timeout)
    try:
        stream.sendall(data)
        return read_to_end(stream)
    finally:
        stream.close()


def text(data):
    return data.decode("utf-8", "replace")


def decode_chunked(body):
    decoded = b""
    rest = body
    while True:
        end = rest.find(b"\r\n")
        if end < 0:
            raise AssertionError("truncated chunked body: %r" % body[-200:])
        size = int(rest[:end].split(b";")[0].strip(), 16)
        rest = rest[end + 2:]
        if size == 0:
            return decoded
        decoded += rest[:size]
        rest = rest[size + 2:]


class Response:
    def __init__(self, raw, head=False):
        self.raw = raw
        boundary = raw.find(b"\r\n\r\n")
        if boundary < 0:
            raise AssertionError("response has no header boundary: %r" % raw[:300])
        lines = raw[:boundary].decode("latin-1").split("\r\n")
        self.status_line = lines[0]
        self.status = int(lines[0].split(" ")[1])
        self.headers = []
        for line in lines[1:]:
            if ":" in line:
                name, value = line.split(":", 1)
                self.headers.append((name.strip().lower(), value.strip()))
        body = raw[boundary + 4:]
        if not head and any(n == "transfer-encoding" and "chunked" in v for n, v in self.headers):
            body = decode_chunked(body)
        self.body = body

    def header(self, name):
        name = name.lower()
        for candidate, value in self.headers:
            if candidate == name:
                return value
        return None

    def cache(self):
        return self.header("x-pam-cache") or "-"

    def json(self):
        try:
            return json.loads(self.body)
        except ValueError as error:
            raise AssertionError("%s: %r" % (error, self.body[:500]))


def response_json(raw):
    """The JSON body of a raw response (chunked bodies are decoded)."""
    if isinstance(raw, str):
        raw = raw.encode("utf-8")
    return Response(raw).json()


def get(port, target, headers=(), method="GET", timeout=30.0):
    lines = ["%s %s HTTP/1.1" % (method, target)]
    if not any(name.lower() == "host" for name, _ in headers):
        lines.append("Host: example.com")
    for name, value in headers:
        lines.append("%s: %s" % (name, value))
    lines.append("Connection: close")
    raw = raw_request(port, "\r\n".join(lines) + "\r\n\r\n", timeout)
    return Response(raw, head=(method == "HEAD"))


def metric_line(textual, name):
    for line in textual.splitlines():
        if line.startswith(name + " "):
            return line[len(name) + 1:].strip()
    return None


# --------------------------------------------------------------------------
# Threads


def run_threads(functions, timeout=120.0):
    """Runs every function on its own thread; returns their results in order
    and re-raises the first exception (a failed assertion in a thread fails
    the test, like a panicking Rust thread joined with unwrap)."""
    results = [None] * len(functions)
    errors = [None] * len(functions)

    def runner(index, function):
        try:
            results[index] = function()
        except BaseException as error:  # noqa: BLE001
            errors[index] = error

    threads = [threading.Thread(target=runner, args=(i, f), daemon=True) for i, f in enumerate(functions)]
    for thread in threads:
        thread.start()
    deadline = time.monotonic() + timeout
    for thread in threads:
        thread.join(max(0.0, deadline - time.monotonic()))
        if thread.is_alive():
            raise AssertionError("a client thread did not finish within %ss" % timeout)
    for error in errors:
        if error is not None:
            raise error
    return results


def sha256_hex(data):
    return hashlib.sha256(data).hexdigest()


def serde_compact(value):
    """serde_json::to_vec of a serde_json::Value as the Rust test built it:
    compact, object keys sorted (no `preserve_order` feature in Cargo.lock)."""
    return json.dumps(value, sort_keys=True, separators=(",", ":"), ensure_ascii=False).encode("utf-8")


def ensure(condition, message):
    if not condition:
        raise AssertionError(message)


def eq(actual, expected, message=""):
    if actual != expected:
        raise AssertionError("%sexpected %r, got %r" % ((message + ": ") if message else "", expected, actual))


def first_line(data):
    return text(data).split("\n", 1)[0].rstrip("\r")


def short(data, size=300):
    value = text(data) if isinstance(data, bytes) else data
    if not value:
        return "<empty response: the connection closed without a byte>"
    return value if len(value) <= size else value[:size] + "...(%d bytes)" % len(value)


def poll_until(predicate, timeout, interval=0.025):
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        if predicate():
            return True
        time.sleep(interval)
    return predicate()

