"""Ports of tests/cluster.rs (`pam start` supervision, recycling, reloads)
on tests/fixtures/server.php.

C-core adaptations, each kept as close to the Rust harness as possible:
- The Rust harness always passed --admin-address and waited for the admin
  /ready. The C core refuses --admin-address ("not available in the C core
  yet"): every cluster first tries it, and when refused records that and
  starts without it; readiness is then "N workers and /ping answers". Tests
  whose assertions need the admin plane report GAP-C.
- Workers: the Rust harness took the master's children, expanding a child
  marked `__zygote`. The C zygote is a forked child with no marker, so a
  direct child of the master that has children of its own is the zygote
  (its children are the workers); a childless direct child (the single
  worker of --workers 1) counts when it holds the port's listening socket,
  which a zygote never does.
- x-request-id is `c<pid>-<seq>` in the C core (Rust: `<worker>-<process>-..`);
  the worker and process identity of a response are both its PID.
"""

import os
import re
import signal
import socket
import threading
import time

from lib import (Proc, eq, ensure, fixture, free_port, proc_children, process_is_running, remove,
                 require_vendor, run_threads, short, temporary_path, test, text)
import lib

REFUSED = "not available in the C core"


class ClusterProcess:
    def __init__(self, context, max_requests, workers, request_timeout_ms=None, failed_generation=None,
                 environment=None, extra=None):
        require_vendor()
        self.context = context
        self.workers = workers
        self.port = free_port()
        self.admin_port = free_port()
        self.admin = True
        self.admin_refusal = ""
        arguments = extra if extra is not None else [
            "--workers", str(workers), "--max-requests", str(max_requests), "--graceful-timeout", "1000",
            "--startup-timeout", "10000", "--restart-backoff", "10", "--watchdog-grace", "50",
        ]
        env = {"PAM_TEST_PORT": str(self.port)}
        if request_timeout_ms is not None:
            env["PAM_TEST_REQUEST_TIMEOUT"] = str(request_timeout_ms)
        if failed_generation is not None:
            env["PAM_TEST_FAIL_GENERATION"] = str(failed_generation)
        env.update(environment or {})
        base = [lib.BIN, "start", fixture("server.php")] + arguments
        self.proc = Proc(base + ["--admin-address", "127.0.0.1:%d" % self.admin_port], env=env, log_name="cluster")
        context.defer(self.proc.cleanup)
        # The C core refuses --admin-address before booting anything.
        deadline = time.monotonic() + 2
        while time.monotonic() < deadline and not self.proc.exited():
            time.sleep(0.02)
        if self.proc.exited() and REFUSED in self.proc.log_tail():
            self.admin = False
            self.admin_refusal = next(
                (line.strip() for line in self.proc.log_tail().splitlines() if REFUSED in line), REFUSED
            )
            self.proc.cleanup()
            self.proc = Proc(base, env=env, log_name="cluster")
            context.defer(self.proc.cleanup)
        self.wait_for_workers(workers)

    # -- process tree -----------------------------------------------------

    def children(self):
        listeners = listening_inodes(self.port)
        workers = set()
        for pid in proc_children(self.proc.pid):
            grandchildren = proc_children(pid)
            if grandchildren:
                workers.update(grandchildren)  # a zygote: its children are the workers
            elif socket_inodes(pid) & listeners:
                workers.add(pid)  # a worker forked by the master itself (--workers 1)
        return workers

    def signal(self, number):
        os.kill(self.proc.pid, number)

    def stop(self):
        if self.proc.exited():
            return
        self.signal(signal.SIGTERM)
        deadline = time.monotonic() + 5
        while time.monotonic() < deadline:
            if self.proc.exited():
                self.proc.stop()
                return
            time.sleep(0.025)
        self.proc.stop()
        raise AssertionError("Pam cluster did not stop gracefully within 5 s: %s" % self.proc.log_tail(600))

    # -- requests ---------------------------------------------------------

    def wait_for_workers(self, workers):
        deadline = time.monotonic() + 15
        while time.monotonic() < deadline:
            if len(self.children()) == workers and self.request()[0]:
                if not self.admin or self.admin_request("/ready").startswith("HTTP/1.1 200 OK"):
                    return
            if self.proc.exited():
                raise AssertionError("Pam cluster exited before becoming ready: %s" % self.proc.log_tail())
            time.sleep(0.025)
        raise AssertionError(
            "Pam cluster did not become ready (%d of %d workers): %s"
            % (len(self.children()), workers, self.proc.log_tail())
        )

    def request(self):
        return self.request_path("/ping?query=cluster")

    def request_path(self, path):
        """(ok, response): ok only for an `HTTP/1.1 200 OK` answer (2 s read timeout)."""
        try:
            stream = socket.create_connection(("127.0.0.1", self.port), timeout=2)
        except OSError as error:
            return False, str(error)
        try:
            stream.settimeout(2)
            stream.sendall(("GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % path).encode())
            chunks = []
            while True:
                data = stream.recv(65536)
                if not data:
                    break
                chunks.append(data)
        except OSError as error:
            return False, str(error)
        finally:
            stream.close()
        response = text(b"".join(chunks))
        return response.startswith("HTTP/1.1 200 OK"), response

    def raw_request(self, request):
        return text(lib.raw_request(self.port, request, timeout=30))

    def admin_request(self, path):
        try:
            return text(
                lib.raw_request(
                    self.admin_port, "GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % path, 5
                )
            )
        except OSError as error:
            return str(error)

    def request_with_retry(self):
        deadline = time.monotonic() + 5
        while time.monotonic() < deadline:
            ok, response = self.request()
            if ok:
                return response
            time.sleep(0.02)
        raise AssertionError("cluster did not return a successful response")

    def gap_if_no_admin(self, what):
        if not self.admin:
            self.context.gap("%s needs the admin control plane; `pam start --admin-address` is refused: %s"
                             % (what, self.admin_refusal))


def listening_inodes(port):
    """Inodes of the TCP sockets listening on `port`."""
    inodes = set()
    for table in ("/proc/net/tcp", "/proc/net/tcp6"):
        try:
            with open(table) as handle:
                lines = handle.read().splitlines()[1:]
        except OSError:
            continue
        for line in lines:
            fields = line.split()
            if fields[3] == "0A" and int(fields[1].rsplit(":", 1)[1], 16) == port:
                inodes.add(int(fields[9]))
    return inodes


def socket_inodes(pid):
    inodes = set()
    try:
        entries = os.listdir("/proc/%d/fd" % pid)
    except OSError:
        return inodes
    for entry in entries:
        try:
            target = os.readlink("/proc/%d/fd/%s" % (pid, entry))
        except OSError:
            continue
        if target.startswith("socket:["):
            inodes.add(int(target[8:-1]))
    return inodes


def request_identity(response):
    request_id = None
    for line in response.split("\r\n"):
        if line.lower().startswith("x-request-id:"):
            request_id = line.split(":", 1)[1].strip()
            break
    ensure(request_id is not None, "cluster response should contain x-request-id: %s" % short(response))
    match = re.match(r"^c(\d+)-", request_id)
    if match:
        return match.group(1), match.group(1)
    parts = request_id.split("-")
    return parts[0], parts[1]


@test
def kills_workers_when_the_master_is_killed(context):
    cluster = ClusterProcess(context, 1000, 2)
    workers = cluster.children()
    eq(len(workers), 2, "workers %r" % workers)
    cluster.signal(signal.SIGKILL)
    cluster.proc.popen.wait(10)
    deadline = time.monotonic() + 5
    while time.monotonic() < deadline and any(process_is_running(pid) for pid in workers):
        time.sleep(0.02)
    alive = [pid for pid in workers if process_is_running(pid)]
    ensure(not alive, "workers survived their killed PAM master: %r" % alive)


@test
def watchdog_replaces_a_worker_stuck_inside_php(context):
    cluster = ClusterProcess(context, 1000, 1, request_timeout_ms=100)
    original = cluster.children()
    eq(len(original), 1, "workers %r" % original)
    # The transport answers the blocked request itself (the PHP thread is
    # stuck), closes the connection and recycles the worker.
    blocked = cluster.raw_request("GET /block HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
    ensure(blocked.startswith("HTTP/1.1 504"), "GET /block: %s" % short(blocked))
    ensure("connection: close" in blocked.lower(), "GET /block without Connection: close: %s" % short(blocked))
    deadline = time.monotonic() + 15
    while time.monotonic() < deadline:
        current = cluster.children()
        if len(current) == 1 and current.isdisjoint(original) and cluster.request()[0]:
            cluster.stop()
            return
        time.sleep(0.02)
    raise AssertionError("watchdog did not replace the stuck worker (workers %r -> %r)" % (original, cluster.children()))


@test
def failed_reload_keeps_the_healthy_generation(context):
    cluster = ClusterProcess(context, 1000, 2, failed_generation=2)
    original = cluster.children()
    cluster.signal(signal.SIGHUP)
    deadline = time.monotonic() + 1.0
    while time.monotonic() < deadline:
        ok, response = cluster.request()
        ensure(ok, "failed reload interrupted traffic: %s" % short(response))
        time.sleep(0.02)
    eq(cluster.children(), original, "workers after a failed reload")
    if cluster.admin:
        ready = cluster.admin_request("/ready")
        ensure(ready.startswith("HTTP/1.1 200 OK"), ready)
        ensure('"generation":1' in ready, ready)
    else:
        cluster.gap_if_no_admin('admin /ready reporting "generation":1')
    cluster.stop()


@test
def recycles_a_worker_whose_engine_hit_a_fatal_error(context):
    cluster = ClusterProcess(context, 1000, 2)
    before = cluster.children()
    eq(len(before), 2, "workers %r" % before)
    # The fatal request itself fails, but the poisoned worker must be
    # replaced instead of answering every later request with a 500.
    cluster.request_path("/engine-fatal")
    deadline = time.monotonic() + 5
    while time.monotonic() < deadline:
        children = cluster.children()
        if len(children) == 2 and children != before:
            break
        time.sleep(0.025)
    after = cluster.children()
    eq(len(after), 2, "workers %r" % after)
    ensure(after != before, "the failed worker was not recycled (%r)" % after)
    for _ in range(20):
        response = cluster.request_with_retry()
        ensure(response.startswith("HTTP/1.1 200"), short(response))
    cluster.stop()


@test
def a_raw_status_line_fails_neither_the_request_nor_the_next_one(context):
    # Symfony's Response::send() sends `HTTP/1.1 200 OK` with header(); the
    # end-of-request reset must not warn about it, or an error handler turns
    # it into a 500.
    cluster = ClusterProcess(context, 1000, 1, environment={"PAM_TEST_STRICT_ERRORS": "1"})
    original = cluster.children()
    for _ in range(3):
        sent = cluster.raw_request("GET /status-line HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
        ensure(sent.startswith("HTTP/1.1 200"), "GET /status-line: %s" % short(sent))
        ensure(sent.endswith("status-line"), "GET /status-line: %s" % short(sent))
        created = cluster.raw_request("GET /response-code HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
        ensure(created.startswith("HTTP/1.1 201"), "GET /response-code: %s" % short(created))
        ensure(created.endswith("created"), "GET /response-code: %s" % short(created))
    eq(cluster.children(), original, "the worker was recycled")
    cluster.stop()


def upload_request(path, size):
    body = (
        "--pam\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.bin\"\r\n"
        "Content-Type: application/octet-stream\r\n\r\n" + "a" * size + "\r\n--pam--\r\n"
    )
    return (
        "POST %s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n"
        "Content-Type: multipart/form-data; boundary=pam\r\nContent-Length: %d\r\n\r\n%s" % (path, len(body), body)
    )


def wait_for_files(directory, expected, what):
    deadline = time.monotonic() + 15
    while True:
        files = os.listdir(directory)
        if len(files) == expected:
            return
        ensure(time.monotonic() < deadline, "%s: %r" % (what, files))
        time.sleep(0.025)


@test
def deletes_the_uploads_of_requests_cut_by_a_deadline_or_a_killed_worker(context):
    uploads = temporary_path("upload-test")
    os.makedirs(uploads)
    context.defer(lambda: remove(uploads))
    ini = "upload_tmp_dir=%s\n" % uploads

    # The PHP thread is blocked past the deadline: 504, then the worker exits
    # without the request ever ending.
    cluster = ClusterProcess(context, 1000, 1, request_timeout_ms=300, environment={"PAM_INI_ENTRIES": ini})
    timed_out = cluster.raw_request(upload_request("/upload-block", 512 * 1024))
    ensure(timed_out.startswith("HTTP/1.1 504"), "POST /upload-block: %s" % short(timed_out))
    wait_for_files(uploads, 0, "a timed-out request left its upload")
    cluster.stop()

    # The worker is killed while PHP holds the upload.
    cluster = ClusterProcess(context, 1000, 1, environment={"PAM_INI_ENTRIES": ini})
    worker = next(iter(cluster.children()))
    request = upload_request("/upload-block", 512 * 1024).encode()

    def client():
        stream = socket.create_connection(("127.0.0.1", cluster.port), timeout=30)
        try:
            try:
                stream.sendall(request)
                while stream.recv(65536):
                    pass
            except OSError:
                pass
        finally:
            stream.close()

    thread = threading.Thread(target=client, daemon=True)
    thread.start()
    wait_for_files(uploads, 1, "the upload was not streamed to disk")
    ensure(worker in cluster.children(), "worker %d is not a worker of this cluster" % worker)
    os.kill(worker, signal.SIGKILL)
    wait_for_files(uploads, 0, "a killed worker left its upload")
    thread.join(35)
    ensure(not thread.is_alive(), "the upload client never finished")
    cluster.stop()
    os.rmdir(uploads)


@test
def recycles_workers_make_before_break_without_dropping_requests(context):
    # Tiny limits recycle each worker many times while clients keep sending
    # requests without retrying: every request must still succeed.
    cluster = ClusterProcess(context, 40, 2, environment={"PAM_TEST_RATE_LIMIT": "0"})
    seen = set()
    lock = threading.Lock()
    deadline = time.monotonic() + 20

    def client():
        failures, processes, sent = [], set(), 0
        while True:
            with lock:
                enough = len(seen) >= 4
            if not (sent < 150 or (not enough and time.monotonic() < deadline)):
                break
            sent += 1
            ok, response = cluster.request()
            if ok:
                process = request_identity(response)[1]
                with lock:
                    seen.add(process)
                processes.add(process)
            else:
                failures.append((response.splitlines() or [""])[0])
        return failures, processes

    failures, processes = [], set()
    for client_failures, client_processes in run_threads([client] * 4, timeout=90):
        failures.extend(client_failures)
        processes.update(client_processes)
    ensure(not failures, "dropped requests (%d): %r" % (len(failures), failures[:10]))
    ensure(len(processes) > 2, "workers were not recycled: %r" % processes)
    cluster.stop()


@test
def exposes_independent_health_and_aggregate_metrics(context):
    cluster = ClusterProcess(context, 1000, 2)
    cluster.request_with_retry()
    if not cluster.admin:
        # Every assertion of this test reads the admin plane (/live,
        # /startup, /ready, /metrics and `pam top <admin url>`).
        cluster.stop()
        raise lib.Gap("`pam start --admin-address` is refused: %s" % cluster.admin_refusal)
    for path in ("/live", "/startup", "/ready"):
        response = cluster.admin_request(path)
        ensure(response.startswith("HTTP/1.1 200 OK"), "%s: %s" % (path, response))
        ensure('"healthy":true' in response, "%s: %s" % (path, response))
        ensure('"readyWorkers":2' in response, "%s: %s" % (path, response))
    deadline = time.monotonic() + 1
    while True:
        metrics = cluster.admin_request("/metrics")
        if "pam_http_active_requests 0" in metrics:
            break
        ensure(time.monotonic() < deadline, "cluster active-request gauge remained stale: %s" % metrics)
        time.sleep(0.02)
    ensure(metrics.startswith("HTTP/1.1 200 OK"), metrics)
    for needle in ("pam_cluster_ready 1", "pam_cluster_workers 2", "pam_http_requests_total",
                   "pam_http_errors_total 0", "# TYPE pam_http_request_duration_seconds histogram",
                   'pam_http_request_duration_seconds_bucket{le="+Inf"}'):
        ensure(needle in metrics, "%s missing: %s" % (needle, metrics))

    def metric_value(response, name):
        for line in response.splitlines():
            if line.startswith(name + " "):
                try:
                    return int(line[len(name) + 1:])
                except ValueError:
                    return 0
        return 0

    baseline = metric_value(metrics, "pam_http_requests_total")
    for _ in range(10):
        cluster.request_with_retry()
    deadline = time.monotonic() + 2
    while True:
        flushed = cluster.admin_request("/metrics")
        if (metric_value(flushed, "pam_http_requests_total") >= baseline + 10
                and metric_value(flushed, "pam_http_active_requests") == 0):
            break
        ensure(time.monotonic() < deadline, "cluster metrics did not flush after traffic stopped: %s" % flushed)
        time.sleep(0.02)
    code, stdout, stderr = lib.run_pam(
        ["top", "http://127.0.0.1:%d" % cluster.admin_port, "--iterations", "1", "--interval-ms", "1"]
    )
    ensure(code == 0, text(stderr))
    ensure("pam_http_requests_total" in text(stdout), text(stdout))
    cluster.stop()


def read_keep_alive_response(stream):
    data = b""
    while True:
        chunk = stream.recv(4096)
        ensure(len(chunk) > 0, "connection closed before a full response")
        data += chunk
        end = data.find(b"\r\n\r\n")
        if end < 0:
            continue
        head = data[:end].decode("latin-1").lower()
        length = None
        for line in head.split("\r\n"):
            if line.startswith("content-length:"):
                try:
                    length = int(line.split(":", 1)[1].strip())
                except ValueError:
                    pass
        ensure(length is not None, "response should declare its content length: %s" % short(data))
        if len(data) >= end + 4 + length:
            return text(data)


@test
def balances_keep_alive_connections_between_workers(context):
    workers, per_worker = 4, 10
    cluster = ClusterProcess(context, 1000000, workers)
    connections = []
    try:
        for _ in range(workers * per_worker):
            stream = socket.create_connection(("127.0.0.1", cluster.port), timeout=5)
            stream.settimeout(5)
            connections.append(stream)
        owners = []
        for round_number in range(2):
            for index, stream in enumerate(connections):
                stream.sendall(b"GET /ping?query=balance HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n")
                response = read_keep_alive_response(stream)
                ensure(response.startswith("HTTP/1.1 200 OK"), short(response))
                worker = request_identity(response)[0]
                if round_number == 0:
                    owners.append(worker)
                else:
                    # A connection, moved or not, stays with the worker serving it.
                    eq(worker, owners[index], "owner of connection %d" % index)
        counts = {}
        for owner in owners:
            counts[owner] = counts.get(owner, 0) + 1
        eq(len(counts), workers, "workers owning connections %r" % counts)
        ensure(max(counts.values()) - min(counts.values()) <= 4, "unbalanced connections: %r" % counts)
    finally:
        for stream in connections:
            stream.close()
    cluster.stop()
