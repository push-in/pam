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

import errno
import json
import os
import re
import shutil
import signal
import socket
import subprocess
import sys
import http.client
import threading
import time

from lib import (Proc, eq, ensure, fixture, free_port, proc_children, process_is_running, remove,
                 require_vendor, run_threads, short, temporary_path, test, text)
import lib

REFUSED = "not available in the C core"


class ClusterProcess:
    def __init__(self, context, max_requests, workers, request_timeout_ms=None, failed_generation=None,
                 environment=None, extra=None, pass_fds=(), script=None, admin=True):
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
        base = [lib.BIN, "start", script or fixture("server.php")] + arguments
        if not admin:
            self.admin = False
            self.proc = Proc(base, env=env, log_name="cluster", pass_fds=pass_fds)
            context.defer(self.proc.cleanup)
            self.wait_for_workers(workers)
            return
        self.proc = Proc(base + ["--admin-address", "127.0.0.1:%d" % self.admin_port], env=env, log_name="cluster",
                         pass_fds=pass_fds)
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
            self.proc = Proc(base, env=env, log_name="cluster", pass_fds=pass_fds)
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
def watchdog_replaces_a_worker_stuck_in_a_websocket_handler(context):
    import base64
    cluster = ClusterProcess(context, 1000, 1, request_timeout_ms=100)
    original = cluster.children()
    eq(len(original), 1, "workers %r" % original)
    stream = socket.create_connection(("127.0.0.1", cluster.port), timeout=5)
    context.defer(stream.close)
    key = base64.b64encode(os.urandom(16)).decode()
    stream.sendall((
        "GET /ws HTTP/1.1\r\nHost: 127.0.0.1:%d\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
        "Sec-WebSocket-Key: %s\r\nSec-WebSocket-Version: 13\r\n\r\n" % (cluster.port, key)
    ).encode())
    head = b""
    while b"\r\n\r\n" not in head:
        chunk = stream.recv(4096)
        ensure(chunk, "websocket upgrade closed: %r" % head)
        head += chunk
    ensure(head.startswith(b"HTTP/1.1 101"), "upgrade: %r" % head[:80])
    # only the upgraded socket is left: an idle worker parks its tick and
    # heartbeat, and the event must bring them back before PHP runs
    time.sleep(0.3)
    payload = b'{"event":"spin","data":{}}'
    mask = os.urandom(4)
    stream.sendall(bytes([0x81, 0x80 | len(payload)]) + mask + bytes(b ^ mask[i % 4] for i, b in enumerate(payload)))
    deadline = time.monotonic() + 8
    while time.monotonic() < deadline:
        current = cluster.children()
        if len(current) == 1 and current.isdisjoint(original):
            ok, response = cluster.request()
            ensure(ok, "GET /ping from the new worker: %s" % short(response))
            cluster.stop()
            return
        time.sleep(0.05)
    raise AssertionError("watchdog did not replace the worker stuck in a WebSocket handler (workers %r -> %r)"
                         % (original, cluster.children()))


def context_switches(pid):
    """Voluntary and involuntary context switches of every thread of pid."""
    total = 0
    for thread in os.listdir("/proc/%d/task" % pid):
        try:
            with open("/proc/%d/task/%s/status" % (pid, thread)) as handle:
                for line in handle:
                    if line.startswith(("voluntary_ctxt_switches:", "nonvoluntary_ctxt_switches:")):
                        total += int(line.split()[1])
        except FileNotFoundError:
            pass  # a thread that just exited
    return total


@test
def an_idle_cluster_sleeps_until_a_connection_or_a_signal(context):
    if not sys.platform.startswith("linux"):
        raise lib.Skip("macOS keeps the 50 ms tick for its accept balancing")
    # without the admin plane, whose health snapshot the master refreshes
    # every 100 ms
    cluster = ClusterProcess(context, 1000, 1, admin=False)
    (worker,) = cluster.children()
    ok, response = cluster.request()
    ensure(ok, "GET /ping: %s" % short(response))
    time.sleep(0.3)  # the connection closed: the next tick parks
    master = cluster.proc.pid
    before = context_switches(worker), context_switches(master)
    time.sleep(2)
    woken = context_switches(worker) - before[0], context_switches(master) - before[1]
    # the worker's tick woke it 40 times in 2 s and the master's poll 20
    # times; the request watchdog thread sleeps for the request timeout, and
    # the master for the watchdog deadline (30 s and more)
    ensure(woken[0] <= 2, "an idle worker woke up %d times in 2 s" % woken[0])
    ensure(woken[1] <= 2, "the master of an idle cluster woke up %d times in 2 s" % woken[1])
    ok, response = cluster.request()
    ensure(ok, "GET /ping after the idle period: %s" % short(response))
    # SIGTERM to the parked worker: it drains and exits at once, not at its
    # next tick
    cluster.stop()


ISOLATION_PROBE = """<?php
declare(strict_types=1);
\\Pam\\Http\\Server::create(static fn (\\Pam\\Http\\Request $request, \\Pam\\Http\\Response $response)
    => $response->json(['disabled' => ini_get('disable_functions'),
        'pdo' => extension_loaded('pdo'), 'curl' => extension_loaded('curl')]))
    ->listen((int) getenv('PAM_TEST_PORT'), '127.0.0.1');
"""


def isolation_probe(context, root, ini_directory, extra_env=None, extensions=("pdo",)):
    """`pam start --php-extension pdo` (or each of `extensions`) of the
    install at `root`, the INI scan as the distribution launcher sets it
    (conf.d plus PAM_PHP_INI_SCAN_DIR): the worker's disable_functions and
    the master's output."""
    port = free_port()
    script = temporary_path("isolation-probe.php")
    with open(script, "w") as handle:
        handle.write(ISOLATION_PROBE)
    context.defer(lambda: remove(script))
    env = {"PAM_TEST_PORT": str(port),
           "PHP_INI_SCAN_DIR": "%s:%s" % (os.path.join(root, "etc", "conf.d"), ini_directory)}
    env.update(extra_env or {})
    argv = [os.path.join(root, "bin", "pam"), "start", script, "--workers", "1"]
    for extension in extensions:
        argv += ["--php-extension", extension]
    proc = Proc(argv, env=env, log_name="isolation")
    context.defer(proc.cleanup)
    deadline = time.monotonic() + 15
    while time.monotonic() < deadline:
        try:
            response = text(lib.raw_request(port, "GET / HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n", 2))
            if response.startswith("HTTP/1.1 200"):
                proc.stop()
                return response.split("\r\n\r\n", 1)[1], proc.log_tail(4000)
        except OSError:
            pass
        if proc.exited():
            break
        time.sleep(0.05)
    raise AssertionError("the isolation probe did not answer: %s" % proc.log_tail())


def built_in_install(context, root):
    """The install at `root` without a single shared module, like the static
    and the macOS layouts. Built from links, never by deleting: a dev build's
    lib and etc are themselves links into the PHP bundle it was built with."""
    built_in = temporary_path("isolation-built-in")
    context.defer(lambda: remove(built_in))
    os.makedirs(os.path.join(built_in, "bin"))
    shutil.copy2(os.path.join(root, "bin", "pam"), os.path.join(built_in, "bin", "pam"))  # its install root
    os.symlink(os.path.join(root, "share"), os.path.join(built_in, "share"))
    if os.path.isdir(os.path.join(root, "libexec")):
        # the static bundle's bin/pam is a front that execs libexec/pam-engine
        os.symlink(os.path.join(root, "libexec"), os.path.join(built_in, "libexec"))
    os.makedirs(os.path.join(built_in, "lib", "php", "extensions"))
    for name in os.listdir(os.path.join(root, "lib")):
        if name != "php":
            os.symlink(os.path.join(root, "lib", name), os.path.join(built_in, "lib", name))
    os.makedirs(os.path.join(built_in, "etc", "conf.d"))
    for name in os.listdir(os.path.join(root, "etc")):
        if name != "conf.d":
            os.symlink(os.path.join(root, "etc", name), os.path.join(built_in, "etc", name))
    return built_in


@test
def extension_isolation_warns_when_every_extension_is_built_in(context):
    # The static Linux x86_64 and the macOS builds link every PHP extension
    # into pam: --php-extension cannot leave one out. pam start says so
    # (PAM-W001) and keeps the INI scan, so a disable_functions hardening in
    # PAM_PHP_INI_SCAN_DIR still applies. A build with shared modules still
    # isolates: no warning, and the scan is off.
    hardening = temporary_path("isolation-ini")
    os.makedirs(hardening)
    context.defer(lambda: remove(hardening))
    with open(os.path.join(hardening, "hardening.ini"), "w") as handle:
        handle.write("disable_functions=curl_init\n")

    root = os.path.dirname(os.path.dirname(os.path.realpath(lib.BIN)))
    modules = os.path.join(root, "lib", "php", "extensions")
    shared = os.path.isdir(modules) and any(name.endswith(".so") for name in os.listdir(modules))
    body, log = isolation_probe(context, root, hardening)
    if shared:
        ensure('"disabled":""' in body, "shared modules: the isolated worker must not scan conf.d: %s\n%s" % (body, log))
        ensure("PAM-W001" not in log, "shared modules: no PAM-W001 expected: %s" % log)
        # The requested module comes from the install, by path: PHP's own
        # extension_dir is where its build looked, not lib/php/extensions.
        ensure('"pdo":true' in body, "shared modules: --php-extension pdo must load the install's pdo: %s\n%s" % (body, log))
        ensure('"curl":false' in body, "shared modules: an extension that was not requested must stay out: %s" % body)
    else:
        # The packaged static or macOS build under test.
        ensure("[PAM-W001]" in log, "no PAM-W001 on this built-in build: %s" % log)
        ensure('"disabled":"curl_init"' in body, "the INI scan must stay on: %s" % body)

    # The same install without a single shared module, like the static and
    # the macOS layouts.
    built_in = built_in_install(context, root)
    body, log = isolation_probe(context, built_in, hardening)
    ensure("[PAM-W001]" in log and "has no effect on this build" in log, "no PAM-W001 on a built-in build: %s" % log)
    ensure('"disabled":"curl_init"' in body, "the INI scan must stay on when nothing can be isolated: %s" % body)


@test
def extension_isolation_loads_no_module_from_outside_a_built_in_install(context):
    # #478: PHP's compiled extension_dir in the static Linux x86_64 build is
    # the distribution's /usr/lib/php/<api>, so `--php-extension NAME` loaded
    # the machine's php8.5-* module, built for another PHP, right after
    # PAM-W001 said the option had no effect. A name that is neither built in
    # nor a module of the install is not passed to PHP, and PAM-W001 names
    # it. Here a PAM_PHP_INI_SCAN_DIR file points extension_dir at a foreign
    # directory holding NAME.so, which is not a module: PHP would warn while
    # loading it.
    root = os.path.dirname(os.path.dirname(os.path.realpath(lib.BIN)))
    built_in = built_in_install(context, root)
    foreign = temporary_path("isolation-foreign")
    os.makedirs(os.path.join(foreign, "modules"))
    context.defer(lambda: remove(foreign))
    with open(os.path.join(foreign, "modules", "pamforeign.so"), "w") as handle:
        handle.write("not a PHP module\n")
    with open(os.path.join(foreign, "foreign.ini"), "w") as handle:
        handle.write("extension_dir=%s\n" % os.path.join(foreign, "modules"))
    body, log = isolation_probe(context, built_in, foreign, extensions=("pamforeign",))
    ensure("[PAM-W001]" in log and "ignored (not a module of this install): pamforeign" in log,
           "PAM-W001 must name the ignored extension: %s" % log)
    ensure("pamforeign.so" not in log and "Unable to load" not in log,
           "PHP was asked to load a module from outside the install: %s" % log)
    ensure(body.startswith("{"), "the worker must serve: %s" % body)

    # Without a php.ini, scan file or -d of its own, PHP's extension_dir stays
    # inside the install (a static bundle's front runs its own libexec).
    process = subprocess.run([os.path.join(built_in, "bin", "pam"), "-r", 'echo ini_get("extension_dir");'],
                             env=dict(os.environ, PHP_INI_SCAN_DIR="", NO_COLOR="1"),
                             stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=30)
    directory = text(process.stdout).strip()
    eq(process.returncode, 0, "pam -r: %s" % text(process.stderr))
    ensure(any(directory == os.path.join(install, "lib", "php", "extensions")
               for install in (built_in, os.path.realpath(built_in), root)),
           "extension_dir must stay inside the install, got %r" % directory)


def queued_response(port, path):
    """The answer to a request sent while another one blocks the worker: the
    response, or the transport error that replaced it (a reset)."""
    try:
        return text(lib.raw_request(port, "GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % path,
                                    timeout=30))
    except OSError as error:
        return "transport error: %r" % error


def queued_keepalive_response(port, path):
    """Like queued_response, but as browsers and HTTP client libraries send it:
    HTTP/1.1 keep-alive (no Connection: close); reads one response."""
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=30)
    try:
        connection.request("GET", path)
        answer = connection.getresponse()
        headers = "".join("%s: %s\r\n" % (name, value) for name, value in answer.getheaders())
        return "HTTP/1.1 %d %s\r\n%s\r\n%s" % (answer.status, answer.reason, headers, text(answer.read()))
    except (OSError, http.client.HTTPException) as error:
        return "transport error: %r" % error
    finally:
        connection.close()


@test
def requests_queued_behind_a_stuck_worker_are_answered_not_reset(context):
    # A handler blocks the PHP thread past requestTimeoutMs: its client gets
    # the 504, and the worker is replaced. The requests that arrived meanwhile,
    # waiting in that worker's listener, must be served by the replacement or
    # get a 503 with Retry-After, never a connection reset (2.2.29 killed the
    # worker and released its listener, so the kernel reset every one).
    # /block sleeps (a signal interrupts it); /spin is CPU-bound (nothing interrupts it).
    for stuck, workers, keepalive in (("/block", 1, False), ("/block", 2, False), ("/spin", 1, False),
                                      ("/spin", 2, False), ("/block", 1, True), ("/spin", 1, True)):
        cluster = ClusterProcess(context, 1000, workers, request_timeout_ms=1000)
        results = {}

        def blocked():
            results["blocked"] = queued_response(cluster.port, stuck)

        blocker = threading.Thread(target=blocked)
        blocker.start()
        time.sleep(0.3)
        # Staggered, as clients arrive: 0.3 s to 0.55 s after the stuck request.
        queued = run_threads([
            (lambda index=index: (time.sleep(0.05 * index), (queued_keepalive_response if keepalive else queued_response)(
                cluster.port, "/ping?query=queued-%d" % index))[1])
            for index in range(6)
        ], timeout=60)
        blocker.join(30)
        blocked_response = results.get("blocked", "")
        ensure(blocked_response.startswith("HTTP/1.1 504"), "%d worker(s), GET %s: %s"
               % (workers, stuck, short(blocked_response)))
        for index, response in enumerate(queued):
            answered = response.startswith("HTTP/1.1 200") or (
                response.startswith("HTTP/1.1 503") and "retry-after: 1" in response.lower()
            )
            ensure(answered, "%d worker(s) stuck in %s, queued %s request %d: %s\n%s"
                   % (workers, stuck, "keep-alive" if keepalive else "Connection: close", index, short(response),
                      cluster.proc.log_tail(1500)))
        cluster.stop()


@test
def keeps_one_stuck_worker_per_slot_while_a_client_keeps_blocking_it(context):
    # A handler that blocks past requestTimeoutMs and outlives the SIGTERM (a
    # retry loop, CPU-bound work) keeps its worker until --graceful-timeout
    # after the replacement is ready. A client that sends one such request per
    # deadline must not pile up one more stuck worker in the slot each time.
    cluster = ClusterProcess(context, 1000, 1, request_timeout_ms=1000, extra=[
        "--workers", "1", "--max-requests", "1000", "--graceful-timeout", "15000",
        "--startup-timeout", "10000", "--restart-backoff", "10", "--watchdog-grace", "50",
    ])
    stop = threading.Event()

    def blocking_client():
        while not stop.is_set():
            queued_response(cluster.port, "/block-retrying")

    client = threading.Thread(target=blocking_client, daemon=True)
    client.start()
    peak = 0
    deadline = time.monotonic() + 10
    while time.monotonic() < deadline:
        peak = max(peak, len(cluster.children()))
        time.sleep(0.1)
    stop.set()
    tail = cluster.proc.log_tail(1500)
    # The stuck handlers outlive a graceful stop too: end the group.
    cluster.proc.stop()
    # The serving worker, the stuck one draining, and one more for the moment
    # an earlier stuck one is killed.
    ensure(peak <= 3, "%d processes in one worker slot\n%s" % (peak, tail))


@test
def a_stuck_worker_answers_the_keep_alive_requests_it_holds(context):
    # A client sends its next request on a keep-alive connection while the
    # worker that owns the connection is stuck in PHP past requestTimeoutMs.
    # The request waits unread in the socket. Once PHP returns, the worker
    # must answer it while it drains, although the connection's idle limit
    # (headerReadTimeoutMs, 100 ms in the fixture) passed meanwhile: the idle
    # timer used to close the connection with the request unread, and the
    # client got a reset. The timeout reached the stuck code, so the answer is
    # 503 with Retry-After, and the client retries on the replacement (ADR
    # 0019, push-in/pam-team#338).
    # /block sleeps, and the master's SIGTERM ends the sleep. /spin and
    # /block-retrying keep the PHP thread in a loop that only the watchdog's
    # interrupt stops, with Pam\Http\RequestTimedOut; the loop used to run
    # until --graceful-timeout killed the worker with the connection.
    # /spin-pure makes no call at all, so under pam start's opcache.jit=tracing
    # only the JIT's interrupt stub reaches it: the stub is built at startup,
    # and a hook installed after it was never called.
    for stuck in ("/block", "/spin", "/block-retrying", "/spin-pure"):
        cluster = ClusterProcess(context, 1000, 1, request_timeout_ms=1000, extra=[
            "--workers", "1", "--max-requests", "1000", "--graceful-timeout", "15000",
            "--startup-timeout", "10000", "--restart-backoff", "10", "--watchdog-grace", "50",
        ])
        held = http.client.HTTPConnection("127.0.0.1", cluster.port, timeout=8)
        results = {}
        try:
            held.request("GET", "/ping?query=before")
            first = held.getresponse()
            eq(first.status, 200, "GET /ping before %s: %s" % (stuck, text(first.read())))
            first.read()

            def blocked():
                results["blocked"] = queued_response(cluster.port, stuck)

            blocker = threading.Thread(target=blocked)
            blocker.start()
            time.sleep(0.3)
            # The worker owns this connection, and its loop is in PHP.
            started = time.monotonic()
            held.request("GET", "/ping?query=held")
            retry = None
            try:
                answer = held.getresponse()
                retry = answer.getheader("retry-after")
                outcome = "HTTP/1.1 %d %s" % (answer.status, text(answer.read()))
            except (OSError, http.client.HTTPException) as error:
                outcome = "transport error: %r" % error
            waited = time.monotonic() - started
            blocker.join(30)
            tail = cluster.proc.log_tail(3000)
            blocked_response = results.get("blocked", "")
            ensure(blocked_response.startswith("HTTP/1.1 504"), "GET %s: %s" % (stuck, short(blocked_response)))
            ensure(outcome.startswith("HTTP/1.1 503") and retry == "1",
                   "the request held by the worker stuck in %s: %s (retry-after %r) after %.1f s\n%s"
                   % (stuck, short(outcome), retry, waited, tail))
            ensure(waited < 5, "the request held by the worker stuck in %s took %.1f s\n%s" % (stuck, waited, tail))
            # The log says where the handler was stuck.
            ensure("Maximum execution time of 1000 ms exceeded" in tail and "server.php" in tail,
                   "no timeout error with the stuck line for %s\n%s" % (stuck, tail))
        finally:
            held.close()
            cluster.stop()


@test
def io_threads_variable_is_reported_once_by_the_master(context):
    # PAM-W002 (no I/O threads since 2.2.29) comes from the master at boot,
    # never from the zygote or a worker, and the workers serve as usual.
    cluster = ClusterProcess(context, 1000, 2, environment={"PAM_IO_THREADS": "1"})
    ok, response = cluster.request()
    ensure(ok, "the cluster must serve with PAM_IO_THREADS set: %s" % short(response))
    log = cluster.proc.log_tail(1 << 20)
    eq(log.count("[PAM-W002]"), 1, "PAM-W002 lines (one, from the master) in %s" % log)
    cluster.stop()


@test
def a_request_that_exits_leaves_nothing_to_the_requests_the_worker_holds(context):
    # A handler leaves through exit(): its finally never runs, so what it set
    # up stays in the engine (here a global; in a Laravel application the
    # open transaction and the template sections of another client). The
    # worker drains. A request it already holds on a keep-alive connection
    # must not run PHP there: 503 with Retry-After, and the client retries on
    # the replacement (push-in/pam-team#361). The fixture closes a keep-alive
    # connection idle for headerReadTimeoutMs: the held one gets 10 s.
    cluster = ClusterProcess(context, 1000, 1, environment={"PAM_TEST_HEADER_READ_TIMEOUT": "10000"})
    held = http.client.HTTPConnection("127.0.0.1", cluster.port, timeout=8)
    try:
        held.request("GET", "/ping?query=before")
        first = held.getresponse()
        eq(first.status, 200, "GET /ping before the exit: %s" % text(first.read()))
        first.read()
        exited = queued_response(cluster.port, "/exit-in-request")
        ensure(exited.startswith("HTTP/1.1 500"), "GET /exit-in-request: %s" % short(exited))
        held.request("GET", "/in-flight")
        retry = None
        try:
            answer = held.getresponse()
            retry = answer.getheader("retry-after")
            outcome = "HTTP/1.1 %d %s" % (answer.status, text(answer.read()))
        except (OSError, http.client.HTTPException) as error:
            outcome = "transport error: %r" % error
        tail = cluster.proc.log_tail(2000)
        ensure("exit-in-request" not in outcome,
               "the held request ran on the engine the exit left: %s\n%s" % (short(outcome), tail))
        ensure(outcome.startswith("HTTP/1.1 503") and retry == "1",
               "the held request after the exit: %s (retry-after %r)\n%s" % (short(outcome), retry, tail))
    finally:
        held.close()
        cluster.stop()


@test
def a_worker_stuck_in_cpu_serves_the_connections_it_holds_and_exits_at_once(context):
    # With a connection limit the listener accepts at once (no TCP_DEFER_ACCEPT),
    # so the one worker owns all three connections before any data. The first
    # sends the CPU-bound /spin (10 s); 0.3 s later, with the worker stuck, the
    # other two send GET /ping. The watchdog's interrupt stops the loop at the
    # deadline: the worker reads and answers both GETs with 503 and
    # Retry-After (the exception reached PHP code, so the engine runs no more
    # PHP: ADR 0019, push-in/pam-team#338), never with a reset, and its
    # process is gone within 2 s of the deadline. Without it, the loop spun on until --graceful-timeout (3 s
    # after the replacement is ready) killed the worker with both connections.
    cluster = ClusterProcess(context, 1000, 1, request_timeout_ms=1000, environment={
        "PAM_TEST_MAX_CONNECTIONS": "64",
    }, extra=[
        "--workers", "1", "--max-requests", "1000", "--graceful-timeout", "3000",
        "--startup-timeout", "10000", "--restart-backoff", "10", "--watchdog-grace", "50",
    ])
    try:
        workers = cluster.children()
        eq(len(workers), 1, "workers %r" % workers)
        (stuck,) = tuple(workers)
        sockets = [lib.connect(cluster.port, 10) for _ in range(3)]
        time.sleep(0.2)  # the worker accepted all three
        started = time.monotonic()
        sockets[0].sendall(b"GET /spin HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
        time.sleep(0.3)  # the worker is stuck in /spin
        for index, stream in enumerate(sockets[1:]):
            stream.sendall(("GET /ping?query=held-%d HTTP/1.1\r\nHost: 127.0.0.1\r\n"
                            "Connection: close\r\n\r\n" % index).encode("latin-1"))
        answers = []
        for stream in sockets:
            try:
                answers.append(text(lib.read_to_end(stream)))
            except OSError as error:
                answers.append("transport error: %r" % error)
            finally:
                stream.close()
        gone = None
        while time.monotonic() - started < 20:
            if stuck not in cluster.children():
                gone = time.monotonic() - started
                break
            time.sleep(0.05)
        tail = cluster.proc.log_tail(3000)
        ensure(answers[0].startswith("HTTP/1.1 504"), "GET /spin: %s" % short(answers[0]))
        for index, answer in enumerate(answers[1:]):
            refused = answer.startswith("HTTP/1.1 503") and "\r\nretry-after: 1\r\n" in answer.lower()
            ensure(refused, "GET /ping %d on a connection the stuck worker held: %s\n%s" % (index, short(answer), tail))
        ensure(gone is not None and gone < 3.0,
               "the stuck worker %d lived %s s after the request (deadline 1 s)\n%s"
               % (stuck, "over 20" if gone is None else "%.1f" % gone, tail))
    finally:
        cluster.stop()


def stuck_worker_with_held_connection(context, stuck_path, held_path):
    """One worker owns two connections (a connection limit makes the listener
    accept at once); the first sends stuck_path, and 0.3 s later, with the
    worker stuck, the second sends held_path. Returns both answers, the time
    the stuck worker took to exit after the first request, and the log."""
    cluster = ClusterProcess(context, 1000, 1, request_timeout_ms=1000, environment={
        "PAM_TEST_MAX_CONNECTIONS": "64",
    }, extra=[
        "--workers", "1", "--max-requests", "1000", "--graceful-timeout", "8000",
        "--startup-timeout", "10000", "--restart-backoff", "10", "--watchdog-grace", "50",
    ])
    try:
        (stuck,) = tuple(cluster.children())
        sockets = [lib.connect(cluster.port, 10) for _ in range(2)]
        time.sleep(0.2)  # the worker accepted both
        started = time.monotonic()
        sockets[0].sendall(("GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % stuck_path).encode("latin-1"))
        time.sleep(0.3)
        sockets[1].sendall(("GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % held_path).encode("latin-1"))
        answers = []
        for stream in sockets:
            try:
                answers.append(text(lib.read_to_end(stream)))
            except OSError as error:
                answers.append("transport error: %r" % error)
            finally:
                stream.close()
        gone = None
        while time.monotonic() - started < 20:
            if stuck not in cluster.children():
                gone = time.monotonic() - started
                break
            time.sleep(0.05)
        return answers, gone, cluster.proc.log_tail(4000)
    finally:
        cluster.stop()


@test
def a_timed_out_request_runs_its_finally_blocks_and_the_worker_drains(context):
    # The interrupt throws Pam\Http\RequestTimedOut: the handler's finally
    # runs (with the fatal error of max_execution_time, the bailout skipped
    # every finally). Nothing tells what the exception cut short, so the
    # request the worker holds gets 503 with Retry-After and runs on the
    # replacement (ADR 0019, push-in/pam-team#338).
    answers, gone, tail = stuck_worker_with_held_connection(context, "/spin-cleanup", "/ping?query=held")
    ensure(answers[0].startswith("HTTP/1.1 504"), "GET /spin-cleanup: %s\n%s" % (short(answers[0]), tail))
    ensure("pam-test: /spin-cleanup ran its finally" in tail, "the finally did not run\n%s" % tail)
    ensure(answers[1].startswith("HTTP/1.1 503") and "\r\nretry-after: 1\r\n" in answers[1].lower()
           and "restarting after a request timeout" in answers[1],
           "the held request after the timed-out one: %s\n%s" % (short(answers[1]), tail))
    # Nimbus logs the exception it caught, with the line the code was stopped at.
    ensure("Pam\\\\Http\\\\RequestTimedOut" in tail and "server.php" in tail,
           "no log of the stopped request with its line\n%s" % tail)
    ensure("php_request_timeout_ignored" not in tail, "the exception was not enough\n%s" % tail)
    ensure(gone is not None and gone < 3.0, "the stuck worker lived %s s after the request\n%s"
           % ("over 20" if gone is None else "%.1f" % gone, tail))


@test
def a_timed_out_request_logs_where_it_was_without_the_arguments(context):
    # A handler without a framework: the runtime answers Pam\Http\RequestTimedOut
    # with a 504 and logs where the code was, frame by frame. With
    # zend.exception_ignore_args off, getTraceAsString() carried the argument
    # values, a password passed to the stuck check included (CWE-532).
    cluster = ClusterProcess(context, 1000, 1, request_timeout_ms=500, script=fixture("plain-timeout.php"), extra=[
        "--workers", "1", "--max-requests", "1000", "--graceful-timeout", "3000",
        "--startup-timeout", "10000", "--restart-backoff", "10", "--watchdog-grace", "50",
    ])
    try:
        answer = text(lib.raw_request(cluster.port, b"GET /login HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n", timeout=10))
        ensure(answer.startswith("HTTP/1.1 504"), "GET /login: %s" % short(answer))
        deadline = time.monotonic() + 5
        tail = ""
        while time.monotonic() < deadline:
            tail = cluster.proc.log_tail(6000)
            if "Request stopped after its timeout" in tail:
                break
            time.sleep(0.1)
        ensure("Request stopped after its timeout" in tail and "verify_login()" in tail and "plain-timeout.php" in tail,
               "no log of where the stopped request was\n%s" % tail)
        ensure("Tr0ub4dor" not in tail and "'alice'" not in tail, "the log carries the stuck call's arguments\n%s" % tail)
    finally:
        cluster.stop()


@test
def a_handler_that_swallows_the_timeout_is_stopped_by_a_fatal_error(context):
    # catch (\Throwable) around the loop swallows Pam\Http\RequestTimedOut:
    # a second later the watchdog asks for the fatal error of
    # max_execution_time, and the worker exits instead of spinning until
    # --graceful-timeout.
    answers, gone, tail = stuck_worker_with_held_connection(context, "/spin-swallowing", "/ping?query=held")
    ensure(answers[0].startswith("HTTP/1.1 504"), "GET /spin-swallowing: %s\n%s" % (short(answers[0]), tail))
    ensure("php_request_timeout_ignored" in tail and "kept running after" in tail,
           "no fatal error after the swallowed exception\n%s" % tail)
    # 1 s deadline + 1 s for the exception, then the fatal error.
    ensure(gone is not None and gone < 4.0, "the stuck worker lived %s s after the request\n%s"
           % ("over 20" if gone is None else "%.1f" % gone, tail))
    # A held request is never reset; after the fatal error no PHP should
    # serve it (push-in/pam-team#361 answers it 503 with Retry-After).
    served = answers[1].startswith("HTTP/1.1 200") or (
        answers[1].startswith("HTTP/1.1 503") and "retry-after: 1" in answers[1].lower())
    ensure(served, "the held request: %s\n%s" % (short(answers[1]), tail))


@test
def a_native_call_past_the_deadline_gets_the_exception_when_it_returns(context):
    # The handler waits in one native call that outlasts the deadline and the
    # second of grace, and that no signal cuts short. The grace counts from the
    # VM taking the interrupt, not from the deadline: when the call returns,
    # the code gets Pam\Http\RequestTimedOut and its finally runs; the held
    # request gets 503 with Retry-After, as after any timeout that reached PHP
    # code (ADR 0019). Counted from the deadline, the fatal error came first:
    # no finally, and a log saying the code kept running after an exception
    # it never saw.
    answers, gone, tail = stuck_worker_with_held_connection(context, "/native-cleanup", "/ping?query=held")
    ensure(answers[0].startswith("HTTP/1.1 504"), "GET /native-cleanup: %s\n%s" % (short(answers[0]), tail))
    ensure("php_request_timeout_ignored" not in tail and "PHP Fatal error" not in tail,
           "a fatal error stopped code that never saw the exception\n%s" % tail)
    ensure("pam-test: /native-cleanup ran its finally" in tail, "the finally did not run\n%s" % tail)
    ensure(answers[1].startswith("HTTP/1.1 503") and "\r\nretry-after: 1\r\n" in answers[1].lower(),
           "the held request after the native call: %s\n%s" % (short(answers[1]), tail))
    # 3 s in the native call, then the exception and the held request.
    ensure(gone is not None and gone < 6.0, "the stuck worker lived %s s after the request\n%s"
           % ("over 20" if gone is None else "%.1f" % gone, tail))


@test
def a_timeout_in_cleanup_never_hands_the_request_state_to_a_held_client(context):
    # The handler sets per-request state and clears it at the end of a finally
    # whose first step is a native call that outlasts the deadline. The
    # Pam\Http\RequestTimedOut thrown when that call returns skips the rest of
    # the finally, and no bailout follows. Another client's request that the
    # worker holds must not run on what is left: it gets 503 with Retry-After,
    # and the worker drains (SEG on push-in/pam-team#338, ADR 0019).
    answers, gone, tail = stuck_worker_with_held_connection(context, "/owner-slow-cleanup", "/owner?query=held")
    ensure(answers[0].startswith("HTTP/1.1 504"), "GET /owner-slow-cleanup: %s\n%s" % (short(answers[0]), tail))
    held = answers[1]
    ensure('"owner":"alice"' not in held, "the held request got the first client's state: %s\n%s" % (short(held), tail))
    refused = held.startswith("HTTP/1.1 503") and "\r\nretry-after: 1\r\n" in held.lower()
    ensure(refused, "the held request: %s\n%s" % (short(held), tail))
    ensure(gone is not None and gone < 6.0, "the stuck worker lived %s s after the request\n%s"
           % ("over 20" if gone is None else "%.1f" % gone, tail))


@test
def a_worker_drains_even_when_the_application_catches_the_timeout(context):
    # The handler catches Pam\Http\RequestTimedOut and answers, as a
    # framework's error handler does. The client already has the watchdog's
    # 504; what the exception cut short is unknown all the same, so the held
    # request gets 503 with Retry-After and the worker drains (ADR 0019).
    answers, gone, tail = stuck_worker_with_held_connection(context, "/spin-caught", "/ping?query=held")
    ensure(answers[0].startswith("HTTP/1.1 504"), "GET /spin-caught: %s\n%s" % (short(answers[0]), tail))
    held = answers[1]
    ensure(held.startswith("HTTP/1.1 503") and "\r\nretry-after: 1\r\n" in held.lower(),
           "the held request after a caught timeout: %s\n%s" % (short(held), tail))
    ensure("php_request_timeout_ignored" not in tail, "the caught exception led to a fatal error\n%s" % tail)
    ensure(gone is not None and gone < 3.0, "the worker lived %s s after the request\n%s"
           % ("over 20" if gone is None else "%.1f" % gone, tail))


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
def ready_stays_healthy_while_max_requests_recycles_workers(context):
    # pam-team#299: the master retired the old worker as soon as its
    # replacement reported ready on the channel, ~10 ms before the replacement
    # published its Ready record. A snapshot taken in between listed neither,
    # and /ready answered 503 until the next 100 ms publish. Make-before-break
    # holds for the count too: /ready stays 200 through every recycle.
    cluster = ClusterProcess(context, 40, 1, environment={"PAM_TEST_RATE_LIMIT": "0"})
    cluster.gap_if_no_admin("/ready during --max-requests recycling")
    cluster.wait_for_workers(1)
    stop = threading.Event()

    def client():
        processes = set()
        while not stop.is_set():
            ok, response = cluster.request()
            if ok:
                processes.add(request_identity(response)[1])
        return processes

    def poller():
        samples, unhealthy = 0, []
        deadline = time.monotonic() + 15
        while time.monotonic() < deadline:
            response = cluster.admin_request("/ready")
            samples += 1
            if not response.startswith("HTTP/1.1 200 OK"):
                unhealthy.append(response.split("\r\n\r\n", 1)[-1][:200])
            time.sleep(0.002)
        stop.set()
        return samples, unhealthy

    results = run_threads([poller] + [client] * 4, timeout=60)
    samples, unhealthy = results[0]
    processes = set().union(*results[1:])
    ensure(len(processes) >= 20, "too few recycles to cover the hand-over: %d worker processes" % len(processes))
    ensure(not unhealthy, "/ready was unhealthy in %d of %d samples across %d workers: %r"
           % (len(unhealthy), samples, len(processes), unhealthy[:3]))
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


# --------------------------------------------------------------------------
# Remaining tests/cluster.rs ports


def wait_for_reload(cluster, previous_workers, deadline_seconds, expected_generation=2):
    """Waits until the reload activated. Rust: admin /ready reports
    `"generation":N`. Without the admin plane (refused by the C core) the
    observable equivalent is a full set of workers disjoint from the ones
    serving before SIGHUP; the generation check itself is recorded as GAP-C."""
    deadline = time.monotonic() + deadline_seconds
    if cluster.admin:
        while '"generation":%d' % expected_generation not in cluster.admin_request("/ready"):
            ensure(time.monotonic() < deadline, "the reload did not activate")
            time.sleep(0.025)
        return
    cluster.gap_if_no_admin('admin /ready reporting "generation":%d' % expected_generation)
    while True:
        current = cluster.children()
        if len(current) == cluster.workers and current.isdisjoint(previous_workers):
            return
        ensure(time.monotonic() < deadline, "the reload did not activate (workers %r -> %r)"
               % (previous_workers, current))
        time.sleep(0.025)


def response_calls(response):
    return lib.response_json(response.encode("latin-1", "replace") if isinstance(response, str) else response)[
        "calls"]


OPCACHE_PROBE = """<?php
declare(strict_types=1);
\\Pam\\Http\\Server::create(static fn (\\Pam\\Http\\Request $request, \\Pam\\Http\\Response $response)
    => $response->json(['opcache' => in_array('Zend OPcache', get_loaded_extensions(), true),
        'status' => opcache_get_status(false) !== false, 'pid' => getmypid()]))
    ->listen((int) getenv('PAM_TEST_PORT'), '127.0.0.1');
"""


@test
def php_extension_opcache_selects_the_built_in_opcache_without_a_warning(context):
    # OPcache is part of the PHP 8.5 engine: there is no opcache.so. pam start
    # once wrote zend_extension=opcache for --php-extension opcache (the
    # docs' php_extensions example), and every worker boot, recycling
    # included, logged "PHP Warning: Failed loading Zend extension 'opcache'".
    port = free_port()
    script = temporary_path("opcache-probe.php")
    with open(script, "w") as handle:
        handle.write(OPCACHE_PROBE)
    context.defer(lambda: remove(script))
    proc = Proc([lib.BIN, "start", script, "--workers", "1", "--max-requests", "2",
                 "--php-extension", "pdo", "--php-extension", "opcache"],
                env={"PAM_TEST_PORT": str(port)}, log_name="opcache")
    context.defer(proc.cleanup)
    bodies = []
    deadline = time.monotonic() + 15
    while len(bodies) < 8 and time.monotonic() < deadline:
        try:
            response = text(lib.raw_request(port, "GET / HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n", 2))
            if response.startswith("HTTP/1.1 200"):
                bodies.append(json.loads(response.split("\r\n\r\n", 1)[1]))
        except (OSError, ValueError):
            pass
        ensure(not proc.exited(), "pam start exited: %s" % proc.log_tail())
        time.sleep(0.05)
    proc.stop()
    log = proc.log_tail(20000)
    eq(len(bodies), 8, "answered requests")
    ensure(len({body["pid"] for body in bodies}) >= 3, "the worker was not recycled: %r" % bodies)
    ensure(all(body["opcache"] and body["status"] for body in bodies), "OPcache must stay on: %r" % bodies)
    ensure("Failed loading Zend extension" not in log, "--php-extension opcache warned: %s" % log)


@test
def recycles_workers_after_the_request_limit(context):
    cluster = ClusterProcess(context, 3, 2)
    workers, processes = set(), set()
    # A recycling worker quiesces its SO_REUSEPORT listener briefly, so
    # recycling is observed over time rather than at an exact request count,
    # and SO_REUSEPORT may send a short run of connections to one slot.
    deadline = time.monotonic() + 5
    while (len(processes) < 3 or len(workers) < 2) and time.monotonic() < deadline:
        response = cluster.request_with_retry()
        worker, process = request_identity(response)
        workers.add(worker)
        processes.add(process)
        time.sleep(0.02)
    eq(workers, {"1", "2"}, "worker slots")
    ensure(len(processes) >= 3, "workers were not recycled: %r" % processes)
    cluster.stop()


@test
def recovers_crashed_workers_and_keeps_serving_during_reload(context):
    cluster = ClusterProcess(context, 1000, 2)
    initial = cluster.children()
    eq(len(initial), 2, "workers %r" % initial)
    crashed = next(iter(initial))
    os.kill(crashed, signal.SIGKILL)
    deadline = time.monotonic() + 5
    while time.monotonic() < deadline:
        children = cluster.children()
        if len(children) == 2 and crashed not in children:
            break
        time.sleep(0.025)
    recovered = cluster.children()
    eq(len(recovered), 2, "workers after the crash %r" % recovered)
    ensure(crashed not in recovered, "the crashed worker %d is still listed" % crashed)
    cluster.request_with_retry()

    cluster.signal(signal.SIGHUP)
    deadline = time.monotonic() + 1.2
    while time.monotonic() < deadline:
        response = cluster.request_with_retry()
        ensure('"query":"cluster"' in response, short(response))
        time.sleep(0.02)
    reloaded = cluster.children()
    eq(len(reloaded), 2, "workers after the reload %r" % reloaded)
    ensure(reloaded.isdisjoint(recovered), "the reload kept workers: %r -> %r" % (recovered, reloaded))
    cluster.stop()


@test
def sigterm_finishes_in_flight_requests_and_reports_draining(context):
    cluster = ClusterProcess(context, 1000, 2)
    result = {}

    def slow():
        stream = socket.create_connection(("127.0.0.1", cluster.port), timeout=5)
        try:
            stream.settimeout(5)
            stream.sendall(b"GET /drain-slow HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
            result["response"] = text(lib.read_to_end(stream))
        finally:
            stream.close()

    thread = threading.Thread(target=slow, daemon=True)
    thread.start()
    # The request is inside PHP (sleeping 400 ms) when the master is told to stop.
    time.sleep(0.15)
    cluster.signal(signal.SIGTERM)
    thread.join(10)
    ensure(not thread.is_alive(), "the in-flight request never finished")
    response = result.get("response", "")
    ensure(response.startswith("HTTP/1.1 200 OK"), "GET /drain-slow: %s" % short(response))
    # PHP saw the drain through pam_draining(), so readiness can answer 503.
    ensure('"draining":true' in response, "GET /drain-slow: %s" % short(response))
    try:
        status = cluster.proc.popen.wait(5)
    except Exception:  # noqa: BLE001
        raise AssertionError("the master did not exit after draining: %s" % cluster.proc.log_tail(600))
    eq(status, 0, "graceful shutdown exit status (log: %s)" % cluster.proc.log_tail(600))


@test
def reloads_under_load_without_failed_requests(context):
    # Clients send without retrying while the cluster reloads three times:
    # every single request must succeed.
    cluster = ClusterProcess(context, 1000000, 2, environment={"PAM_TEST_RATE_LIMIT": "0"})
    original = cluster.children()
    stop = threading.Event()

    def client():
        sent, failures = 0, []
        while not stop.is_set():
            sent += 1
            ok, response = cluster.request()
            if not ok:
                failures.append((response.splitlines() or [""])[0])
        return sent, failures

    def driver():
        for _ in range(3):
            time.sleep(0.7)
            cluster.signal(signal.SIGHUP)
        time.sleep(1.0)
        stop.set()
        return 0, []

    sent, failures = 0, []
    for client_sent, client_failures in run_threads([client] * 4 + [driver], timeout=60)[:4]:
        sent += client_sent
        failures.extend(client_failures)
    ensure(not failures, "%d of %d requests failed: %r" % (len(failures), sent, failures[:10]))
    ensure(sent > 200, "the load generator sent only %d requests" % sent)
    ensure(cluster.children().isdisjoint(original), "the reloads did not replace the workers")
    cluster.stop()


@test
def recycled_workers_and_reloads_reuse_the_listeners_the_master_keeps(context):
    cluster = ClusterProcess(context, 30, 2, environment={"PAM_TEST_RATE_LIMIT": "0"})
    listeners = listening_inodes(cluster.port)
    eq(len(listeners), 2, "one listener per worker (%r)" % listeners)
    # The master holds every listener, so no recycle or reload closes one.
    ensure(listeners <= socket_inodes(cluster.proc.pid),
           "the master does not hold the listeners %r (holds %r)" % (listeners, socket_inodes(cluster.proc.pid)))

    first_workers = cluster.children()
    deadline = time.monotonic() + 20
    while cluster.children() <= first_workers:
        ensure(time.monotonic() < deadline, "workers were not recycled")
        cluster.request()
    while len(cluster.children()) != 2:
        ensure(time.monotonic() < deadline, "the recycled worker did not exit")
        time.sleep(0.025)
    before_reload = cluster.children()
    cluster.signal(signal.SIGHUP)
    wait_for_reload(cluster, before_reload, 10)
    cluster.request_with_retry()
    # Recycled and reloaded workers adopted the same two sockets. Workers of
    # the first generation may still be draining (they no longer hold one).
    eq(listening_inodes(cluster.port), listeners, "listening sockets after the reload")
    deadline = time.monotonic() + 10
    while True:
        workers = cluster.children()
        held = [len(socket_inodes(worker) & listeners) for worker in workers]
        if len(workers) == 2 and all(count == 1 for count in held):
            break
        ensure(time.monotonic() < deadline, "workers %r hold %r of the master's listeners" % (workers, held))
        time.sleep(0.025)
    cluster.stop()


@test
def propagates_tagged_cache_purges_to_every_worker(context):
    # Rust: start_with_cache() boots (and stops) a plain cluster first, then
    # a 2-worker cluster with the fixture's response cache on /cached.
    ClusterProcess(context, 1000, 2).stop()
    cluster = ClusterProcess(
        context, 1000, 2,
        environment={"PAM_TEST_RESPONSE_CACHE": "1", "PAM_TEST_CACHE_TTL": "30000"},
        extra=["--workers", "2", "--max-requests", "1000", "--startup-timeout", "10000"],
    )
    warmed = set()
    for _ in range(40):
        ok, response = cluster.request_path("/cached")
        ensure(ok, "GET /cached: %s" % short(response))
        warmed.add(request_identity(response)[0])
        eq(response_calls(response), 1, "calls (%s)" % short(response))
        if len(warmed) == 2:
            break
    eq(len(warmed), 2, "both worker caches must be warmed")

    purge = cluster.raw_request(
        "POST /__pam/cache/purge HTTP/1.1\r\nHost: 127.0.0.1\r\n"
        "Authorization: Bearer pam-test-cache-purge-secret-32-bytes\r\nContent-Type: application/json\r\n"
        "Content-Length: 17\r\nConnection: close\r\n\r\n{\"tag\":\"catalog\"}"
    )
    ensure(purge.startswith("HTTP/1.1 200"), "POST /__pam/cache/purge: %s" % short(purge))
    time.sleep(0.15)

    refreshed = set()
    for _ in range(40):
        ok, response = cluster.request_path("/cached")
        ensure(ok, "GET /cached: %s" % short(response))
        refreshed.add(request_identity(response)[0])
        eq(response_calls(response), 2, "calls after the purge (%s)" % short(response))
        if len(refreshed) == 2:
            break
    eq(len(refreshed), 2, "purge must reach both workers")
    cluster.stop()


def fork_probe(cluster):
    ok, response = cluster.request_path("/fork")
    ensure(ok, "GET /fork: %s" % short(response))
    return lib.response_json(response.encode("utf-8"))


def fork_probes(cluster, workers):
    """Samples /fork until `workers` distinct worker PIDs answered, keeping
    every response in order."""
    probes, pids = [], set()
    deadline = time.monotonic() + 10
    while len(pids) < workers:
        ensure(time.monotonic() < deadline, "only %d workers answered" % len(pids))
        probe = fork_probe(cluster)
        pids.add(probe["pid"])
        probes.append(probe)
    return probes


def oom_score_adj(pid):
    with open("/proc/%d/oom_score_adj" % pid) as handle:
        return int(handle.read().strip())


def read_file(path):
    try:
        with open(path) as handle:
            return handle.read()
    except OSError:
        return ""


@test
def post_boot_zygote_forks_isolated_workers_from_the_booted_application(context):
    directory = temporary_path("post-boot")
    os.makedirs(directory)
    context.defer(lambda: remove(directory))
    log = os.path.join(directory, "fork.log")
    # A connection the application opens while booting and never closes.
    peer = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    peer.bind(("127.0.0.1", 0))
    peer.listen(16)
    context.defer(peer.close)
    peer_port = peer.getsockname()[1]
    connections = []
    received_event = threading.Event()

    def acceptor():
        while True:
            try:
                stream, _ = peer.accept()
            except OSError:
                return

            def reader(stream=stream):
                stream.settimeout(30)
                data, closed = b"", False
                try:
                    while True:
                        chunk = stream.recv(65536)
                        if not chunk:
                            closed = True
                            break
                        data += chunk
                except OSError:
                    closed = False
                finally:
                    stream.close()
                connections.append((closed, data))
                received_event.set()

            threading.Thread(target=reader, daemon=True).start()

    threading.Thread(target=acceptor, daemon=True).start()

    workers = 4
    cluster = ClusterProcess(
        context, 1000, workers,
        environment={
            "PAM_PREFORK_BOOT": "app", "PAM_TEST_FORK": "1", "PAM_TEST_FORK_LOG": log,
            "PAM_TEST_BOOT_SOCKET_PORT": str(peer_port),
        },
    )
    # The zygote closed the boot connection before forking: its peer sees
    # EOF without a single byte, and no worker ever writes into it.
    ensure(received_event.wait(10), "the boot-time connection was never closed")
    closed, received = connections[0]
    ensure(closed and received == b"", "boot connection: closed=%r received=%r" % (closed, received))

    probes = fork_probes(cluster, workers)
    boot_pid = probes[0]["bootPid"]
    first_by_pid, requests_by_pid = {}, {}
    for probe in probes:
        pid = probe["pid"]
        ensure(pid != boot_pid, "workers must not be the zygote: %r" % probe)
        eq(probe["bootPid"], boot_pid, "booted once: %r" % probe)
        eq(probe["forked"], True, "forked: %r" % probe)
        eq(probe["socket"], "failed", "a worker wrote into a boot-time connection")
        # Each worker has its own offset in files opened while booting.
        seen = requests_by_pid.get(pid, 0)
        eq(probe["offset"], seen * 5, "offset: %r" % probe)
        eq(probe["chunk"], probe["expected"], "a shared file offset: %r" % probe)
        requests_by_pid[pid] = seen + 1
        first_by_pid.setdefault(pid, probe)
    for key in ("mt", "rand", "lcg", "uniqid", "shuffle"):
        values = {json_text(probe[key]) for probe in first_by_pid.values()}
        eq(len(values), workers, "workers drew the same %s: %r" % (key, values))
    # The OOM killer prefers a worker over the zygote all workers depend on.
    for pid in first_by_pid:
        eq(oom_score_adj(pid), min(oom_score_adj(boot_pid) + 300, 1000), "oom_score_adj of worker %d" % pid)
    workers_seen = {probe["worker"] for probe in first_by_pid.values()}
    eq(len(workers_seen), workers, "PAM_WORKER_ID values %r" % workers_seen)

    log_text = read_file(log)
    before = [line for line in log_text.splitlines() if line.startswith("before:")]
    eq(before, ["before:%d" % boot_pid], "fork log %r" % log_text)
    after = len([line for line in log_text.splitlines() if line.startswith("after:")])
    eq(after, workers, "after-fork hooks (log %r)" % log_text)

    # A recycled or crashed worker is forked again from the same booted
    # zygote, in milliseconds, and the before-fork hooks do not run again.
    victim = next(iter(first_by_pid))
    ensure(victim in cluster.children(), "probe pid %d is not a worker of this cluster" % victim)
    os.kill(victim, signal.SIGKILL)
    deadline = time.monotonic() + 10
    while victim in cluster.children() or len(cluster.children()) < workers:
        ensure(time.monotonic() < deadline, "the killed worker was not replaced")
        time.sleep(0.01)
    replacement = fork_probes(cluster, workers)
    ensure(all(probe["bootPid"] == boot_pid for probe in replacement), "replacement probes %r" % replacement)
    log_text = read_file(log)
    eq(len([line for line in log_text.splitlines() if line.startswith("before:")]), 1, "before-fork hooks")

    # A reload boots a fresh zygote from the current code.
    cluster.signal(signal.SIGHUP)
    deadline = time.monotonic() + 10
    if not cluster.admin:
        cluster.gap_if_no_admin('admin /ready reporting "generation":2')
    while True:
        ensure(time.monotonic() < deadline, "the reload did not activate")
        ready = cluster.admin_request("/ready") if cluster.admin else ""
        if not cluster.admin or (ready.startswith("HTTP/1.1 200") and '"generation":2' in ready):
            ok, response = cluster.request_path("/fork")
            if ok and lib.response_json(response.encode("utf-8"))["bootPid"] != boot_pid:
                break
        time.sleep(0.025)
    log_text = read_file(log)
    eq(len([line for line in log_text.splitlines() if line.startswith("before:")]), 2, "before-fork hooks (%r)"
       % log_text)
    cluster.stop()
    # Requested explicitly, the zygote closes the connection instead of
    # falling back, and says that its client has to reconnect.
    output = master_output(cluster)
    ensure("closed a connection to 127.0.0.1:%d left open after boot (fd " % peer_port in output
           and "the client that owns it must reconnect" in output and "post-boot zygote disabled" not in output,
           "master output: %s" % output[-2000:])


def json_text(value):
    import json
    return json.dumps(value)


@test
def post_boot_zygote_falls_back_to_pre_boot_forking_with_a_log_line(context):
    directory = temporary_path("post-boot-fallback")
    os.makedirs(directory)
    context.defer(lambda: remove(directory))
    log = os.path.join(directory, "fork.log")
    cluster = ClusterProcess(
        context, 1000, 2,
        environment={
            "PAM_PREFORK_BOOT": "app", "PAM_TEST_FORK": "1", "PAM_TEST_FORK_NO_SERVER_IN_ZYGOTE": "1",
            "PAM_TEST_FORK_LOG": log,
        },
    )
    probes = fork_probes(cluster, 2)
    for probe in probes:
        # Pre-boot workers boot the application themselves.
        eq(probe["forked"], False, "forked: %r" % probe)
        eq(probe["bootPid"], probe["pid"], "bootPid: %r" % probe)
    cluster.stop()
    # Rust redirected the master's stderr to a file; the Proc log holds it.
    output = cluster.proc.log_tail(1 << 20)
    ensure("post-boot zygote disabled (the script did not start an HTTP server)" in output
           and "falling back to pre-boot forking" in output,
           "master output: %s" % output[-2000:])
    ensure("before:" not in read_file(log), "before-fork hooks ran: %r" % read_file(log))


def start_with_a_boot_that_throws(workers):
    """`pam start` on the fixture whose boot throws (generation 1): exit code and stderr."""
    require_vendor()
    code, _, stderr = lib.run_pam(
        ["start", fixture("server.php"), "--workers", str(workers), "--startup-timeout", "10000"],
        env={"PAM_TEST_PORT": str(free_port()), "PAM_TEST_FAIL_GENERATION": "1"},
    )
    return code, text(stderr)


def ensure_the_boot_error_was_reported_once(code, output):
    eq(code, 70, "exit code; stderr: %s" % output[-2000:])
    eq(output.count("Uncaught RuntimeException: Intentional startup failure for generation 1"), 1,
       "the application's error, once: %s" % output[-4000:])
    ensure("falling back to pre-boot forking" not in output, "fell back: %s" % output[-2000:])
    ensure("[PAM-E004]" in output and "the application failed while booting" in output
           and "Fix: fix the application error printed above, then retry the command" in output
           and "run `pam doctor`" not in output, "PAM-E004: %s" % output[-2000:])


@test
def a_boot_that_throws_is_reported_once_and_not_repeated_in_every_worker(context):
    """The post-boot zygote ran the application's boot and it threw: the
    error is the application's, and booting it again in each worker (the
    fallback, which is for connections and pipes left open) only printed it
    N + 1 times."""
    code, output = start_with_a_boot_that_throws(4)
    ensure_the_boot_error_was_reported_once(code, output)
    ensure("cannot start worker 1: the application failed while booting (exit status 255)" in output,
           "zygote report: %s" % output[-2000:])


@test
def a_single_worker_whose_boot_throws_points_to_the_application_error(context):
    """--workers 1 has no zygote: its worker exits with PHP's 255 before
    readiness, and PAM-E004 points to the error above, not to `pam doctor`."""
    code, output = start_with_a_boot_that_throws(1)
    ensure_the_boot_error_was_reported_once(code, output)
    ensure("worker 1 generation 1 exited before readiness with exit status: 255; the application failed while "
           "booting, see the error above" in output, "worker report: %s" % output[-2000:])


@test
def a_reload_whose_boot_throws_keeps_the_generation_without_booting_every_worker(context):
    cluster = ClusterProcess(context, 1000, 3, failed_generation=2)
    original = cluster.children()
    cluster.signal(signal.SIGHUP)
    deadline = time.monotonic() + 10
    while "failed readiness; keeping generation 1" not in master_output(cluster):
        ensure(time.monotonic() < deadline, "no reload failure: %s" % master_output(cluster)[-2000:])
        time.sleep(0.02)
    ok, response = cluster.request()
    ensure(ok, "the healthy generation stopped serving: %s" % short(response))
    eq(cluster.children(), original, "workers after the failed reload")
    output = master_output(cluster)
    eq(output.count("Uncaught RuntimeException: Intentional startup failure for generation 2"), 1,
       "generation 2 booted once: %s" % output[-4000:])
    ensure("the application failed while booting (exit status 255)" in output
           and "falling back to pre-boot forking" not in output, "master output: %s" % output[-2000:])
    cluster.stop()


def boot_peer(context):
    """A TCP peer the application connects to while booting; answers nothing."""
    peer = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    peer.bind(("127.0.0.1", 0))
    peer.listen(16)
    context.defer(peer.close)
    accepted = []

    def acceptor():
        while True:
            try:
                stream, _ = peer.accept()
            except OSError:
                return
            accepted.append(stream)

    threading.Thread(target=acceptor, daemon=True).start()
    return peer.getsockname()[1]


def master_output(cluster):
    # Rust redirected the master's stderr to a file; the Proc log holds it.
    return cluster.proc.log_tail(1 << 20)


def fork_environment(context, name, **extra):
    """PAM_TEST_FORK with its hook log in a private directory, plus `extra`."""
    directory = temporary_path(name)
    os.makedirs(directory)
    context.defer(lambda: remove(directory))
    environment = {"PAM_TEST_FORK": "1", "PAM_TEST_FORK_LOG": os.path.join(directory, "fork.log")}
    environment.update(extra)
    return environment


@test
def post_boot_zygote_falls_back_when_the_boot_left_a_connection_open(context):
    """By default a connection the boot left open keeps the workers booting
    the application themselves, as 2.2.28 did: few clients reconnect on their
    own, and closing it in the zygote failed every request.

    The master sends no spawn command before the zygote answers: the fallback
    zygote exits with nothing of the master unread (#121; on Darwin a worker
    channel left in flight there broke the next worker's channel)."""
    port = boot_peer(context)
    workers = 2
    cluster = ClusterProcess(
        context, 1000, workers,
        environment=fork_environment(context, "boot-connection", PAM_TEST_BOOT_SOCKET_PORT=str(port),
                                     PAM_PREFORK_DEBUG="1"),
    )
    for probe in fork_probes(cluster, workers):
        eq(probe["forked"], False, "forked: %r" % probe)
        eq(probe["bootPid"], probe["pid"], "each worker boots: %r" % probe)
        eq(probe["socket"], "written", "each worker writes into its own connection: %r" % probe)
    cluster.stop()
    output = master_output(cluster)
    ensure("post-boot zygote disabled (the application left 1 connection open after boot (fd " in output
           and ": connection to 127.0.0.1:%d)" % port in output and "PAM_PREFORK_BOOT=app" in output
           and "falling back to pre-boot forking" in output, "master output: %s" % output[-2000:])
    ensure("with a command of the master unread" not in output, "master output: %s" % output[-2000:])


LOSE_CLAIM_REPLY = r"""
#define _GNU_SOURCE
#include <dlfcn.h>
#include <fcntl.h>
#include <stdlib.h>
#include <string.h>
#include <sys/socket.h>
#include <unistd.h>

/* Worker 1 of generation 1 loses the master's reply to its listener claim
 * once, as a channel the kernel flushed: the reply is consumed and the read
 * says end-of-file (#121). The marker file makes it happen once in all. */
ssize_t recvmsg(int fd, struct msghdr *message, int flags)
{
    static ssize_t (*next)(int, struct msghdr *, int);
    if (next == NULL) {
        next = (ssize_t (*)(int, struct msghdr *, int)) dlsym(RTLD_NEXT, "recvmsg");
    }
    ssize_t got = next(fd, message, flags);
    const char *id = getenv("PAM_WORKER_ID");
    const char *generation = getenv("PAM_WORKER_GENERATION");
    const char *marker = getenv("PAM_TEST_LOSE_CLAIM_REPLY");
    int type = 0;
    socklen_t length = sizeof type;
    if (got <= 0 || (flags & MSG_DONTWAIT) != 0 || id == NULL || strcmp(id, "1") != 0 || generation == NULL
        || strcmp(generation, "1") != 0 || marker == NULL
        || getsockopt(fd, SOL_SOCKET, SO_TYPE, &type, &length) != 0 || type != SOCK_SEQPACKET) {
        return got;
    }
    int created = open(marker, O_WRONLY | O_CREAT | O_EXCL | O_CLOEXEC, 0600);
    if (created < 0) {
        return got;
    }
    close(created);
    for (struct cmsghdr *cmsg = CMSG_FIRSTHDR(message); cmsg != NULL; cmsg = CMSG_NXTHDR(message, cmsg)) {
        if (cmsg->cmsg_level == SOL_SOCKET && cmsg->cmsg_type == SCM_RIGHTS) {
            size_t count = (cmsg->cmsg_len - CMSG_LEN(0)) / sizeof(int);
            for (size_t i = 0; i < count; i++) {
                int received;
                memcpy(&received, CMSG_DATA(cmsg) + i * sizeof(int), sizeof received);
                close(received);
            }
        }
    }
    message->msg_controllen = 0;
    return 0;
}
"""


@test
def starts_again_a_worker_that_lost_its_channel_while_booting(context):
    """A worker that reads end-of-file where the master's reply to its
    listener claim should be cannot serve (on Darwin it has no listener of its
    own): it exits with EX_TEMPFAIL and the master starts it again, a bounded
    number of times, instead of failing the boot with PAM-E004 (#121)."""
    compiler = shutil.which("cc")
    ensure(compiler is not None, "a C compiler (cc) builds the recvmsg shim")
    directory = temporary_path("lose-claim-reply")
    os.makedirs(directory)
    context.defer(lambda: remove(directory))
    source = os.path.join(directory, "shim.c")
    with open(source, "w") as handle:
        handle.write(LOSE_CLAIM_REPLY)
    shim = os.path.join(directory, "shim.so")
    built = subprocess.run([compiler, "-shared", "-fPIC", "-o", shim, source, "-ldl"], capture_output=True, text=True)
    ensure(built.returncode == 0, "shim build: %s" % built.stderr)
    marker = os.path.join(directory, "lost")
    workers = 2
    cluster = ClusterProcess(context, 1000, workers,
                             environment={"LD_PRELOAD": shim, "PAM_TEST_LOSE_CLAIM_REPLY": marker})
    ensure(os.path.exists(marker), "worker 1 never claimed its listener through the shim")
    for _ in range(4):
        ok, body = cluster.request()
        ensure(ok, "request after the restart: %r" % (body,))
    cluster.stop()
    output = master_output(cluster)
    ensure("cannot adopt the listener for 127.0.0.1:%d (reply: " % cluster.port in output
           and "worker 1 generation 1 lost its channel to the master before readiness; starting it again" in output
           and "PAM-E004" not in output, "master output: %s" % output[-2000:])


def process_state(pid):
    """The state letter of /proc/<pid>/stat ('Z' for a zombie), None once reaped."""
    try:
        with open("/proc/%d/stat" % pid) as handle:
            return handle.read().rsplit(")", 1)[1].split()[0]
    except (OSError, IndexError):
        return None


def parent_pid(pid):
    with open("/proc/%d/stat" % pid) as handle:
        return int(handle.read().rsplit(")", 1)[1].split()[1])


@test
def post_boot_zygote_fallback_survives_a_master_that_reads_it_late(context):
    """The zygote falls back and exits while the master, stopped, waits for
    its answer before sending the first spawn command (#121). The master reads
    the fallback late, after the zygote is gone, and must still start the
    workers, each booting the application."""
    port = boot_peer(context)
    directory = temporary_path("late-fallback")
    os.makedirs(directory)
    context.defer(lambda: remove(directory))
    gate = os.path.join(directory, "gate")
    driven = []

    def drive():
        deadline = time.monotonic() + 15
        while not os.path.exists(gate + ".booting"):
            if time.monotonic() > deadline:
                return
            time.sleep(0.01)
        zygote = int(read_file(gate + ".booting"))
        master = parent_pid(zygote)
        time.sleep(0.3)  # the master waits for the zygote's answer by now
        os.kill(master, signal.SIGSTOP)
        try:
            with open(gate, "w"):
                pass
            while process_state(zygote) not in ("Z", None):  # exited, its channel closed
                if time.monotonic() > deadline:
                    return
                time.sleep(0.01)
            driven.append(zygote)
        finally:
            os.kill(master, signal.SIGCONT)

    driver = threading.Thread(target=drive, daemon=True)
    driver.start()
    workers = 2
    cluster = ClusterProcess(
        context, 1000, workers,
        environment=fork_environment(context, "late-fallback", PAM_TEST_BOOT_SOCKET_PORT=str(port),
                                     PAM_TEST_BOOT_GATE=gate),
    )
    driver.join(5)
    ensure(driven, "the zygote never waited at the gate, or did not exit while the master was stopped")
    for probe in fork_probes(cluster, workers):
        eq(probe["forked"], False, "forked: %r" % probe)
        eq(probe["bootPid"], probe["pid"], "each worker boots: %r" % probe)
    cluster.stop()
    output = master_output(cluster)
    ensure("post-boot zygote disabled (the application left 1 connection open after boot" in output
           and "PAM-E004" not in output, "master output: %s" % output[-2000:])


@test
def post_boot_zygote_falls_back_when_the_boot_left_a_pipe_open(context):
    """A helper started at boot over proc_open pipes would be shared by every
    worker (one request reading another's answer): by default each worker
    boots, and starts, its own."""
    workers = 2
    cluster = ClusterProcess(context, 1000, workers, environment=fork_environment(context, "boot-pipe", PAM_TEST_BOOT_PIPE="1"))
    for probe in fork_probes(cluster, workers):
        eq(probe["forked"], False, "forked: %r" % probe)
        eq(probe["bootPid"], probe["pid"], "each worker boots: %r" % probe)
        eq(probe["pipe"], "echoed", "each worker talks to its own helper: %r" % probe)
    cluster.stop()
    output = master_output(cluster)
    ensure("post-boot zygote disabled (the application left 2 connections open after boot (fd " in output
           and ": pipe)" in output, "master output: %s" % output[-2000:])


@test
def post_boot_zygote_falls_back_when_the_boot_left_a_socket_pair_open(context):
    """The same helper over proc_open's 'socket' descriptors talks through
    socket pairs instead of pipes: they count as connections, and the log
    says what they are."""
    workers = 2
    cluster = ClusterProcess(
        context, 1000, workers, environment=fork_environment(context, "boot-socket-pair", PAM_TEST_BOOT_PIPE="socket"),
    )
    for probe in fork_probes(cluster, workers):
        eq(probe["forked"], False, "forked: %r" % probe)
        eq(probe["bootPid"], probe["pid"], "each worker boots: %r" % probe)
        eq(probe["pipe"], "echoed", "each worker talks to its own helper: %r" % probe)
    cluster.stop()
    output = master_output(cluster)
    ensure("post-boot zygote disabled (the application left 2 connections open after boot (fd " in output
           and ": connection to an unnamed unix socket)" in output, "master output: %s" % output[-2000:])


@test
def post_boot_zygote_falls_back_when_the_boot_left_a_pseudo_terminal_open(context):
    """The same helper over proc_open's 'pty' descriptors (Symfony
    Process::setPty()) talks through the master of a pseudo-terminal, a
    character device: shared by the workers, one request reads another's
    answer, so it counts as a connection too."""
    workers = 2
    cluster = ClusterProcess(
        context, 1000, workers, environment=fork_environment(context, "boot-pty", PAM_TEST_BOOT_PIPE="pty"),
    )
    probes = fork_probes(cluster, workers)
    if probes[0]["pipe"] == "unsupported":
        cluster.stop()
        raise lib.Skip("this PHP has no pseudo-terminal support in proc_open")
    for probe in probes:
        eq(probe["forked"], False, "forked: %r" % probe)
        eq(probe["bootPid"], probe["pid"], "each worker boots: %r" % probe)
        eq(probe["pipe"], "echoed", "each worker talks to its own helper: %r" % probe)
    cluster.stop()
    output = master_output(cluster)
    ensure("post-boot zygote disabled (the application left " in output
           and ": pseudo-terminal)" in output, "master output: %s" % output[-2000:])


@test
def post_boot_zygote_requested_closes_the_pseudo_terminal_the_boot_left_open(context):
    """PAM_PREFORK_BOOT=app: the pseudo-terminal the boot opened reads EOF
    and writes EPIPE in the workers (never another's data)."""
    workers = 2
    cluster = ClusterProcess(
        context, 1000, workers,
        environment=fork_environment(context, "boot-pty-app", PAM_PREFORK_BOOT="app", PAM_TEST_BOOT_PIPE="pty"),
    )
    probes = fork_probes(cluster, workers)
    if probes[0]["pipe"] == "unsupported":
        cluster.stop()
        raise lib.Skip("this PHP has no pseudo-terminal support in proc_open")
    boot_pid = probes[0]["bootPid"]
    for probe in probes:
        eq(probe["forked"], True, "forked: %r" % probe)
        eq(probe["bootPid"], boot_pid, "booted once: %r" % probe)
        eq(probe["pipe"], "closed", "the boot helper's pseudo-terminal: %r" % probe)
    cluster.stop()
    output = master_output(cluster)
    ensure("closed a pseudo-terminal left open after boot (fd " in output, "master output: %s" % output[-2000:])


@test
def post_boot_zygote_without_boot_connections_forks_from_the_booted_application(context):
    """No connection, no pipe left open by the boot (a file is fine): the
    workers are forked from the booted application."""
    workers = 2
    cluster = ClusterProcess(context, 1000, workers, environment=fork_environment(context, "boot-plain"))
    probes = fork_probes(cluster, workers)
    boot_pid = probes[0]["bootPid"]
    for probe in probes:
        eq(probe["forked"], True, "forked: %r" % probe)
        eq(probe["bootPid"], boot_pid, "booted once: %r" % probe)
    cluster.stop()
    output = master_output(cluster)
    ensure("post-boot zygote ready" in output and "post-boot zygote disabled" not in output,
           "master output: %s" % output[-2000:])


@test
def post_boot_zygote_requested_closes_the_pipes_the_boot_left_open(context):
    """PAM_PREFORK_BOOT=app forks from the booted application anyway: a pipe
    the boot opened reads EOF in the workers (never another's data)."""
    workers = 2
    cluster = ClusterProcess(
        context, 1000, workers,
        environment=fork_environment(context, "boot-pipe-app", PAM_PREFORK_BOOT="app", PAM_TEST_BOOT_PIPE="1"),
    )
    probes = fork_probes(cluster, workers)
    boot_pid = probes[0]["bootPid"]
    for probe in probes:
        eq(probe["forked"], True, "forked: %r" % probe)
        eq(probe["bootPid"], boot_pid, "booted once: %r" % probe)
        eq(probe["pipe"], "closed", "the boot helper's pipe: %r" % probe)
    cluster.stop()
    output = master_output(cluster)
    ensure("closed a pipe left open after boot (fd " in output, "master output: %s" % output[-2000:])


SOCKET_WITHOUT_INODE = r"""
#define _GNU_SOURCE
#include <dlfcn.h>
#include <fcntl.h>
#include <stddef.h>
#include <stdlib.h>
#include <sys/socket.h>
#include <sys/stat.h>
#include <unistd.h>

/* What macOS's fstat() gives a TCP or UDP socket (XNU's soo_stat()): no
 * device and no inode. A unix socket keeps its inode there too. */
static void forget_identity(int fd, dev_t *device, ino_t *inode, mode_t mode)
{
    int family = 0;
    socklen_t length = sizeof family;
    if (S_ISSOCK(mode) && getsockopt(fd, SOL_SOCKET, SO_DOMAIN, &family, &length) == 0 && family != AF_UNIX) {
        *device = 0;
        *inode = 0;
        /* Proof the shim is in the process (a static pam ignores LD_PRELOAD). */
        const char *marker = getenv("PAM_TEST_SOCKET_WITHOUT_INODE");
        if (marker != NULL) {
            close(open(marker, O_WRONLY | O_CREAT | O_CLOEXEC, 0600));
        }
    }
}

int fstat(int fd, struct stat *info)
{
    static int (*real)(int, struct stat *);
    if (real == NULL) {
        real = (int (*)(int, struct stat *)) dlsym(RTLD_NEXT, "fstat");
    }
    int rc = real(fd, info);
    if (rc == 0) {
        forget_identity(fd, &info->st_dev, &info->st_ino, info->st_mode);
    }
    return rc;
}

int fstat64(int fd, struct stat64 *info)
{
    static int (*real)(int, struct stat64 *);
    if (real == NULL) {
        real = (int (*)(int, struct stat64 *)) dlsym(RTLD_NEXT, "fstat64");
    }
    int rc = real(fd, info);
    if (rc == 0) {
        forget_identity(fd, &info->st_dev, &info->st_ino, info->st_mode);
    }
    return rc;
}
"""


def socket_identity_environment(context, emulated):
    """The environment of a run that sees sockets as macOS does: with
    `emulated`, on Linux, an LD_PRELOAD shim makes fstat() give a TCP or UDP
    socket st_dev = st_ino = 0, so the boot snapshot names it by its family,
    type and addresses there too (#391). Without, the platform's own fstat()."""
    if not emulated:
        return {}
    if not sys.platform.startswith("linux"):
        raise lib.Skip("emulates macOS's socket fstat() with LD_PRELOAD on Linux; on macOS the plain contract runs")
    compiler = shutil.which("cc")
    ensure(compiler is not None, "a C compiler (cc) builds the fstat shim")
    directory = temporary_path("socket-without-inode")
    os.makedirs(directory)
    context.defer(lambda: remove(directory))
    source = os.path.join(directory, "shim.c")
    with open(source, "w") as handle:
        handle.write(SOCKET_WITHOUT_INODE)
    shim = os.path.join(directory, "shim.so")
    built = subprocess.run([compiler, "-shared", "-fPIC", "-o", shim, source, "-ldl"], capture_output=True, text=True)
    ensure(built.returncode == 0, "shim build: %s" % built.stderr)
    return {"LD_PRELOAD": shim, "PAM_TEST_SOCKET_WITHOUT_INODE": os.path.join(directory, "used")}


def ensure_socket_identity_emulated(environment):
    """With the shim of socket_identity_environment(), pam called fstat() on a
    TCP socket through it (a static build ignores LD_PRELOAD)."""
    marker = environment.get("PAM_TEST_SOCKET_WITHOUT_INODE")
    ensure(marker is None or os.path.exists(marker), "pam never called fstat() on a TCP socket through the shim")


def inherited_connection(context):
    """A connected TCP socket the test passes to pam, as a supervisor would:
    closed once pam has its copy."""
    port = boot_peer(context)
    connection = socket.create_connection(("127.0.0.1", port), timeout=2)
    context.defer(connection.close)
    return connection


def start_inherited(context, environment, log_name, sockets, workers):
    """`pam fixture/server.php` with PAM_WORKERS=`workers` and `sockets`
    passed at their fd numbers (closed here once pam has them); the address
    of its /fork endpoint and the process."""
    require_vendor()
    server = ClusterProcess.__new__(ClusterProcess)
    server.port = free_port()
    environment = dict(environment, PAM_WORKERS=str(workers), PAM_TEST_PORT=str(server.port))
    try:
        proc = Proc([lib.BIN, fixture("server.php")], env=environment, log_name=log_name,
                    pass_fds=tuple(item.fileno() for item in sockets))
    finally:
        for item in sockets:
            item.close()
    context.defer(proc.cleanup)
    deadline = time.monotonic() + 10
    while not server.request_path("/fork")[0]:
        ensure(time.monotonic() < deadline and not proc.exited(), "the cluster did not answer: %s" % proc.log_tail())
        time.sleep(0.05)
    return server, proc


def keeps_inherited_sockets(context, emulated):
    workers = 2
    environment = fork_environment(context, "boot-inherited", PAM_TEST_BOOT_LISTENER="1",
                                   **socket_identity_environment(context, emulated))
    ours, theirs = socket.socketpair(socket.AF_UNIX, socket.SOCK_STREAM)
    context.defer(ours.close)
    connection = inherited_connection(context)
    inherited = {theirs.fileno(): os.fstat(theirs.fileno()).st_ino,
                 connection.fileno(): os.fstat(connection.fileno()).st_ino}
    server, proc = start_inherited(context, environment, "cluster-inherited", (theirs, connection), workers)
    probes = fork_probes(server, workers)
    if os.path.isdir("/proc/self/fd"):
        for pid in {probe["pid"] for probe in probes}:
            for fd, inode in inherited.items():
                eq(os.readlink("/proc/%d/fd/%d" % (pid, fd)), "socket:[%d]" % inode,
                   "fd %d of worker %d (an inherited socket)" % (fd, pid))
    listener = probes[0]["listener"]
    ensure(isinstance(listener, int) and listener > 0, "the boot listener: %r" % probes[0])
    with socket.create_connection(("127.0.0.1", listener), timeout=2):
        pass
    proc.stop()
    output = proc.log_tail(1 << 20)
    ensure("cannot disconnect" not in output and "left open after boot" not in output,
           "cluster output: %s" % output[-2000:])
    ensure_socket_identity_emulated(environment)


@test
def forking_keeps_inherited_sockets_and_the_listeners_the_boot_opened(context):
    """Only what the boot opened is closed before the PAM_WORKERS cluster
    forks: a connected socket the process had before it booted (one its
    supervisor passed, unix or TCP) is the same socket in every worker, a
    listener the boot opened keeps listening, and no socket open before the
    boot is touched (macOS's libSystem opens AF_SYSTEM sockets before main)."""
    keeps_inherited_sockets(context, emulated=False)


@test
def forking_keeps_inherited_sockets_without_an_inode(context):
    """The same where a TCP socket has no inode (macOS, emulated on Linux):
    its unchanged family, type and addresses keep it the inherited one."""
    keeps_inherited_sockets(context, emulated=True)


def closes_a_connection_on_a_reused_inherited_fd(context, emulated):
    workers = 2
    port = boot_peer(context)
    connection = inherited_connection(context)
    reused = connection.fileno()
    environment = fork_environment(context, "boot-reused-fd", PAM_TEST_BOOT_SOCKET_PORT=str(port),
                                   PAM_TEST_BOOT_REUSE_FD=str(reused), PAM_INI_ENTRIES="ffi.enable=1",
                                   **socket_identity_environment(context, emulated))
    server, proc = start_inherited(context, environment, "cluster-reused-fd", (connection,), workers)
    probes = fork_probes(server, workers)
    if probes[0]["reused"] == "unsupported":
        proc.stop()
        raise lib.Skip("this PHP has no FFI to reuse the inherited descriptor")
    for probe in probes:
        eq(probe["reused"], "failed", "a worker wrote into the connection the boot opened on fd %d: %r" % (reused, probe))
    proc.stop()
    output = proc.log_tail(1 << 20)
    ensure("closed a connection to 127.0.0.1:%d left open after boot (fd %d)" % (port, reused) in output,
           "cluster output: %s" % output[-2000:])
    ensure_socket_identity_emulated(environment)


@test
def forking_closes_a_connection_the_boot_opened_on_an_inherited_fd_number(context):
    """The boot closes a socket the process inherited and opens a connection
    that takes the same fd number: that connection is the boot's, and the
    PAM_WORKERS cluster closes it before forking (#209, #391)."""
    closes_a_connection_on_a_reused_inherited_fd(context, emulated=False)


@test
def forking_closes_a_connection_the_boot_opened_on_an_inherited_fd_number_without_an_inode(context):
    """The same where a TCP socket has no inode (macOS, emulated on Linux):
    the new peer address tells the connection from the inherited one."""
    closes_a_connection_on_a_reused_inherited_fd(context, emulated=True)


def composer_autoload_app(context, name):
    """A project whose Composer autoload opens a connection, as an autoload
    "files" entry with a global database or cache client does: the runtime
    requires vendor/autoload.php before the script. The script is the fixture
    server, and the connection goes to PAM_TEST_AUTOLOAD_SOCKET_PORT."""
    directory = temporary_path(name)
    os.makedirs(os.path.join(directory, "vendor"))
    context.defer(lambda: remove(directory))
    with open(os.path.join(directory, "composer.json"), "w") as handle:
        handle.write("{}\n")
    with open(os.path.join(directory, "vendor", "autoload.php"), "w") as handle:
        handle.write(
            "<?php\n"
            "(static function (): void {\n"
            "    $port = getenv('PAM_TEST_AUTOLOAD_SOCKET_PORT');\n"
            "    if (is_string($port) && $port !== '') {\n"
            "        $GLOBALS['pamTestAutoloadSocket'] = stream_socket_client(\"tcp://127.0.0.1:{$port}\", $code, $message, 2.0);\n"
            "    }\n"
            "})();\n"
        )
    script = os.path.join(directory, "server.php")
    quoted = "'" + fixture("server.php").replace("\\", "\\\\").replace("'", "\\'") + "'"
    with open(script, "w") as handle:
        handle.write("<?php\nrequire %s;\n" % quoted)
    return script


@test
def forking_closes_a_connection_the_composer_autoload_opened(context):
    """What the project's Composer autoload opens is the application's, like
    what its script opens: the PAM_WORKERS cluster closes that connection
    before forking, so no two workers share it (the boot snapshot is taken
    before vendor/autoload.php is required)."""
    require_vendor()
    workers = 2
    port = boot_peer(context)
    script = composer_autoload_app(context, "autoload-connection")
    server = ClusterProcess.__new__(ClusterProcess)
    server.port = free_port()
    environment = fork_environment(context, "autoload-connection", PAM_WORKERS=str(workers),
                                   PAM_TEST_PORT=str(server.port), PAM_TEST_AUTOLOAD_SOCKET_PORT=str(port))
    proc = Proc([lib.BIN, script], env=environment, log_name="cluster-autoload")
    context.defer(proc.cleanup)
    deadline = time.monotonic() + 10
    while not server.request_path("/fork")[0]:
        ensure(time.monotonic() < deadline and not proc.exited(), "the cluster did not answer: %s" % proc.log_tail())
        time.sleep(0.05)
    for probe in fork_probes(server, workers):
        eq(probe["socket"], "failed", "a worker wrote into the connection the autoload opened: %r" % probe)
    proc.stop()
    output = proc.log_tail(1 << 20)
    ensure("closed a connection to 127.0.0.1:%d left open after boot" % port in output,
           "cluster output: %s" % output[-2000:])


@test
def post_boot_zygote_falls_back_when_the_composer_autoload_left_a_connection_open(context):
    """By default the zygote counts a connection the project's Composer
    autoload opened as one the boot left open: the workers boot the
    application themselves, each with its own connection."""
    port = boot_peer(context)
    workers = 2
    cluster = ClusterProcess(
        context, 1000, workers, script=composer_autoload_app(context, "autoload-zygote"),
        environment=fork_environment(context, "autoload-zygote", PAM_TEST_AUTOLOAD_SOCKET_PORT=str(port)),
    )
    for probe in fork_probes(cluster, workers):
        eq(probe["forked"], False, "forked: %r" % probe)
        eq(probe["bootPid"], probe["pid"], "each worker boots: %r" % probe)
        eq(probe["socket"], "written", "each worker writes into its own connection: %r" % probe)
    cluster.stop()
    output = master_output(cluster)
    ensure("post-boot zygote disabled (the application left 1 connection open after boot (fd " in output
           and ": connection to 127.0.0.1:%d)" % port in output, "master output: %s" % output[-2000:])


@test
def post_boot_zygote_requested_closes_the_connection_the_composer_autoload_opened(context):
    """PAM_PREFORK_BOOT=app forks from the booted application anyway and
    closes, before forking, the connection the Composer autoload opened."""
    port = boot_peer(context)
    workers = 2
    cluster = ClusterProcess(
        context, 1000, workers, script=composer_autoload_app(context, "autoload-app"),
        environment=fork_environment(context, "autoload-app", PAM_PREFORK_BOOT="app",
                                     PAM_TEST_AUTOLOAD_SOCKET_PORT=str(port)),
    )
    probes = fork_probes(cluster, workers)
    boot_pid = probes[0]["bootPid"]
    for probe in probes:
        eq(probe["forked"], True, "forked: %r" % probe)
        eq(probe["bootPid"], boot_pid, "booted once: %r" % probe)
        eq(probe["socket"], "failed", "a worker wrote into the connection the autoload opened: %r" % probe)
    cluster.stop()
    output = master_output(cluster)
    ensure("closed a connection to 127.0.0.1:%d left open after boot" % port in output,
           "master output: %s" % output[-2000:])


def websocket_welcome(port, path="/ws"):
    """Minimal RFC 6455 client: upgrades and returns (status line, first text frame)."""
    import base64
    stream = socket.create_connection(("127.0.0.1", port), timeout=5)
    try:
        stream.settimeout(5)
        key = base64.b64encode(os.urandom(16)).decode()
        stream.sendall((
            "GET %s HTTP/1.1\r\nHost: 127.0.0.1:%d\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            "Sec-WebSocket-Key: %s\r\nSec-WebSocket-Version: 13\r\n\r\n" % (path, port, key)
        ).encode())
        data = b""
        while b"\r\n\r\n" not in data:
            chunk = stream.recv(4096)
            ensure(chunk, "websocket upgrade closed: %r" % data)
            data += chunk
        head, rest = data.split(b"\r\n\r\n", 1)
        status = head.split(b"\r\n", 1)[0].decode("latin-1")

        def need(size):
            nonlocal rest
            while len(rest) < size:
                chunk = stream.recv(4096)
                ensure(chunk, "websocket closed mid-frame")
                rest += chunk
            value, rest = rest[:size], rest[size:]
            return value

        header = need(2)
        length = header[1] & 0x7F
        if length == 126:
            length = int.from_bytes(need(2), "big")
        elif length == 127:
            length = int.from_bytes(need(8), "big")
        payload = need(length)
        mask = os.urandom(4)
        stream.sendall(bytes([0x88, 0x80]) + mask)  # Close, no payload
        return status, payload.decode("utf-8", "replace")
    finally:
        stream.close()


@test
def routes_requests_to_isolated_specialized_pools(context):
    require_vendor()
    port, admin_port = free_port(), free_port()
    base = [lib.BIN, "start", fixture("server.php"), "--ingress-address", "127.0.0.1:%d" % port,
            "--pool", "api=1@/api,/a/very-long-prefix", "--pool", "admin=1@/api/admin", "--pool", "web=1@*",
            "--startup-timeout", "3000"]
    env = {"PAM_TEST_PORT": "3000"}
    proc = Proc(base + ["--admin-address", "127.0.0.1:%d" % admin_port], env=env, log_name="pools")
    context.defer(proc.cleanup)
    admin = True
    deadline = time.monotonic() + 2
    while time.monotonic() < deadline and not proc.exited():
        time.sleep(0.02)
    if proc.exited() and REFUSED in proc.log_tail():
        refusal = next((line.strip() for line in proc.log_tail().splitlines() if REFUSED in line), REFUSED)
        proc.cleanup()
        if "--admin-address" not in refusal or "--ingress-address" in refusal or "--pool" in refusal:
            raise lib.Gap("pools need `pam start --ingress-address/--pool`: %s" % refusal)
        admin = False
        context.gap("admin /ready, /metrics and SIGHUP generation need the admin plane: %s" % refusal)
        proc = Proc(base, env=env, log_name="pools")
        context.defer(proc.cleanup)
        deadline = time.monotonic() + 2
        while time.monotonic() < deadline and not proc.exited():
            time.sleep(0.02)
        if proc.exited() and REFUSED in proc.log_tail():
            refusal = next((line.strip() for line in proc.log_tail().splitlines() if REFUSED in line), REFUSED)
            raise lib.Gap("pools need `pam start --ingress-address/--pool`: %s" % refusal)

    def request_path(path):
        try:
            response = text(lib.raw_request(
                port, "GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % path, timeout=2))
        except OSError as error:
            return False, str(error)
        return response.startswith("HTTP/1.1 200 OK"), response

    def admin_request(path):
        try:
            return text(lib.raw_request(
                admin_port, "GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % path, timeout=5))
        except OSError as error:
            return str(error)

    def wait_for_path(path, expected, seconds):
        deadline = time.monotonic() + seconds
        last = ""
        while time.monotonic() < deadline:
            _, response = request_path(path)
            if expected in response:
                return response
            last = response
            ensure(not proc.exited(), "Pam cluster exited while waiting for %s: %s" % (path, proc.log_tail()))
            time.sleep(0.025)
        raise AssertionError("Pam cluster did not serve %s with %s: %s" % (path, expected, short(last)))

    # wait_for_workers(3): three pool workers, /ping answers, /ready 200.
    deadline = time.monotonic() + 15
    while True:
        ok = request_path("/ping?query=cluster")[0]
        if ok and (not admin or admin_request("/ready").startswith("HTTP/1.1 200 OK")):
            break
        ensure(not proc.exited(), "Pam cluster exited before becoming ready: %s" % proc.log_tail())
        ensure(time.monotonic() < deadline, "Pam cluster did not become ready: %s" % proc.log_tail())
        time.sleep(0.025)

    api = request_path("/api/pool")[1]
    web = request_path("/pool")[1]
    ensure('"pool":"api"' in api, short(api))
    ensure('"pool":"web"' in web, short(web))
    admin_pool = request_path("/api/admin/pool")[1]
    ensure('"pool":"admin"' in admin_pool, short(admin_pool))

    if admin:
        ready = admin_request("/ready")
        snapshot = lib.response_json(ready.encode("utf-8"))
        api_pid = next(worker for worker in snapshot["workers"] if worker["pool"] == "api")["pid"]
        # A crash in the API heap must not interrupt the independent web pool.
        os.kill(api_pid, signal.SIGKILL)
        ensure('"pool":"web"' in request_path("/pool")[1], "the web pool was interrupted")
        wait_for_path("/api/pool", '"pool":"api"', 5)
        deadline = time.monotonic() + 2
        while True:
            metrics = admin_request("/metrics")
            if 'pam_pool_http_requests_total{pool="api"}' in metrics:
                break
            ensure(time.monotonic() < deadline, "pool metrics were not published: %s" % metrics)
            time.sleep(0.02)
        ensure('pam_pool_workers{pool="api"} 1' in metrics, metrics)
        ensure('pam_pool_workers{pool="web"} 1' in metrics, metrics)

    os.kill(proc.pid, signal.SIGHUP)
    deadline = time.monotonic() + 5
    while admin and time.monotonic() < deadline:
        response = admin_request("/ready")
        if '"generation":2' in response and response.startswith("HTTP/1.1 200"):
            break
        time.sleep(0.025)
    wait_for_path("/api/pool", '"pool":"api"', 5)
    wait_for_path("/pool", '"pool":"web"', 5)
    status, welcome = websocket_welcome(port)
    ensure(" 101 " in status + " ", "websocket upgrade: %s" % status)
    ensure("welcome" in welcome, welcome)


def log_records(cluster, marker):
    """(records, broken): the JSON log lines whose message starts with marker,
    and the lines that mention it but do not parse."""
    with open(cluster.proc.log_path, "rb") as handle:
        lines = handle.read().decode("utf-8", "replace").splitlines()
    records, broken = [], []
    for line in lines:
        if marker not in line:
            continue
        try:
            record = json.loads(line)
        except ValueError:
            broken.append(line)
            continue
        if str(record.get("message", "")).startswith(marker):
            records.append(record)
        else:
            broken.append(line)
    return records, broken


@test
def a_watchdog_timeout_record_stays_whole_while_workers_log(context):
    # The watchdog wrote php_request_timeout with fprintf too, in 128-byte
    # pieces on the unbuffered stderr: when a worker got stuck, the lines of
    # the workers still logging landed inside its record, and a log collector
    # lost the timeout event (push-in/pam-team#505). The C runtime writes each
    # of its records with one write now. 12 workers, a 1 s deadline: 12
    # requests spin past it, twice, while 24 clients keep the others logging;
    # every timeout record must parse.
    cluster = ClusterProcess(context, 1000, 12, request_timeout_ms=1000, script=fixture("plain-log.php"),
                             environment={"PAM_TEST_MAX_CONNECTIONS": "64"})
    try:
        done = threading.Event()

        def burst():
            deadline = time.monotonic() + 40
            while not done.is_set() and time.monotonic() < deadline:
                cluster.request_path("/burst")  # a stuck worker may hold it: only the log counts

        answers = []

        def spin():
            time.sleep(0.3)  # the bursts are under way
            answers.append(cluster.request_path("/spin")[1])

        def spins():
            try:
                for _ in range(2):  # a second wave once the stuck workers are replaced
                    run_threads([spin] * 12, timeout=30)
                    cluster.wait_for_workers(12)
                time.sleep(0.5)  # the bursts keep going while the deadlines pass
            finally:
                done.set()

        run_threads([burst] * 24 + [spins], timeout=60)
        time.sleep(0.5)  # the last lines reach the log
        with open(cluster.proc.log_path, "rb") as handle:
            lines = handle.read().decode("utf-8", "replace").splitlines()
        timeouts, broken = 0, []
        for line in lines:
            if "php_request_timeout" not in line and "recycling this worker" not in line:
                continue
            try:
                record = json.loads(line)
            except ValueError:
                broken.append(line)
                continue
            if record.get("event") == "php_request_timeout" and record.get("timeoutMs") == 1000:
                timeouts += 1
            else:
                broken.append(line)
        ensure(not broken, "%d broken timeout records, for example:\n%s" % (len(broken), "\n".join(broken[:2])[:1500]))
        # A spin that a stuck worker already held gets 503 instead of its own deadline.
        timed_out = sum(1 for answer in answers if answer.startswith("HTTP/1.1 504"))
        ensure(timed_out >= 6,
               "only %d of 24 spins hit the deadline: %s" % (timed_out, [short(a) for a in answers][:3]))
        eq(timeouts, timed_out, "php_request_timeout records for the 504 answers")
    finally:
        cluster.stop()


@test
def workers_logging_at_once_keep_every_record_whole(context):
    # The workers of `pam start` share stderr. The embed SAPI wrote a log line
    # with fprintf, which goes out in 128-byte pieces on an unbuffered stream:
    # records written at the same time interleaved, and a log collector lost
    # them (push-in/pam-team#233). Each record is one write now. Four workers
    # log 200 records of about 1 KB each, all at once.
    cluster = ClusterProcess(context, 1000, 4, script=fixture("plain-log.php"),
                             environment={"PAM_TEST_MAX_CONNECTIONS": "64"})
    try:
        def burst():
            ok, response = cluster.request_path("/burst")
            ensure(ok, "GET /burst: %s" % short(response))

        run_threads([burst] * 8, timeout=60)
        time.sleep(0.3)  # the last lines reach the log
        records, broken = log_records(cluster, "burst")
        ensure(not broken, "%d interleaved log lines, for example:\n%s" % (len(broken), "\n".join(broken[:3])[:1500]))
        eq(len(records), 8 * 200, "whole burst records")
        ensure(all(len(json.dumps(record).encode()) < 4096 for record in records[:5]), "records of about 1 KB")
    finally:
        cluster.stop()


@test
def a_huge_log_record_is_cut_to_one_pipe_write(context):
    # A pipe (systemd, Docker) keeps a write whole only up to PIPE_BUF (4096
    # bytes): a record stays within it, with its fields, the message and the
    # strings of its context cut on a character boundary, and "truncated".
    cluster = ClusterProcess(context, 1000, 1, script=fixture("plain-log.php"))
    try:
        ok, response = cluster.request_path("/huge")
        ensure(ok, "GET /huge: %s" % short(response))
        time.sleep(0.2)
        with open(cluster.proc.log_path, "rb") as handle:
            lines = [line for line in handle.read().split(b"\n") if b'"huge ' in line]
        eq(len(lines), 1, "log lines of the huge record")
        line = lines[0]
        ensure(len(line) + 1 <= 4096, "the huge record is %d bytes with its newline" % (len(line) + 1))
        record = json.loads(line.decode("utf-8"))  # strict: valid UTF-8, no cut character
        ensure(record.get("truncated") is True, "no truncated flag: %s" % line[:300])
        ensure(record["level"] == "error" and record["message"].startswith("huge mmm"), line[:300])
        ensure(record["context"]["sql"].startswith("SELECT ç") and record["context"]["sql"].endswith("…"),
               "the context's string is cut: %s" % line[:300])
        eq(record["context"]["rows"][1], "short", "a short string of the context")
    finally:
        cluster.stop()


@test
def an_exception_message_that_is_not_utf8_still_reaches_the_log(context):
    # An exception message that copies the request with bytes that are not
    # UTF-8 made the runtime's log throw JsonException: the log showed only
    # "HTTP dispatch protocol failure", without the exception, and the 500
    # page with exposeErrors failed the same way (push-in/pam-team#230).
    cluster = ClusterProcess(context, 1000, 1, script=fixture("plain-log.php"))
    try:
        ok, response = cluster.request_path("/invalid-utf8")
        ensure(response.startswith("HTTP/1.1 500"), "GET /invalid-utf8: %s" % short(response))
        ensure("cannot parse �� as a date" in response, "the exposed message: %s" % short(response))
        time.sleep(0.2)
        records, broken = log_records(cluster, "Unhandled request exception")
        ensure(not broken, "broken lines: %s" % broken[:2])
        eq(len(records), 1, "logged unhandled exceptions")
        eq(records[0]["context"]["exception"], "RuntimeException", "the logged exception")
        eq(records[0]["context"]["message"], "cannot parse �� as a date", "the logged message")
        tail = cluster.proc.log_tail(4000)
        ensure("HTTP dispatch protocol failure" not in tail, "the log lost the exception\n%s" % tail)
    finally:
        cluster.stop()


class PrivateAddressCluster:
    """`pam start tests/fixtures/private_address.php` with the admin plane, for
    the private loopback addresses of the task pool and of --pool (#239)."""

    def __init__(self, context, arguments, log_name):
        self.port, self.admin_port, app_port = free_port(), free_port(), free_port()
        ingress = "--ingress-address" in arguments
        argv = [lib.BIN, "start", fixture("private_address.php")]
        argv += [value.replace("@PORT@", str(self.port)) for value in arguments]
        argv += ["--admin-address", "127.0.0.1:%d" % self.admin_port, "--startup-timeout", "10000",
                 "--graceful-timeout", "1000"]
        # behind --ingress-address the pool workers listen on their private address
        self.proc = Proc(argv, env={"PAM_PORT": str(app_port if ingress else self.port)}, log_name=log_name)
        context.defer(self.proc.cleanup)

    def get(self, path):
        response = text(lib.raw_request(
            self.port, "GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % path, timeout=10))
        ensure(response.startswith("HTTP/1.1 200"), "GET %s: %s" % (path, short(response)))
        return response.split("\r\n\r\n", 1)[1]

    def wait_ready(self, workers, replaced=None):
        """The /ready snapshot once `workers` are ready and none of them is `replaced`."""
        deadline = time.monotonic() + 20
        last = ""
        while time.monotonic() < deadline:
            ensure(not self.proc.exited(), "the cluster exited: %s" % self.proc.log_tail())
            try:
                last = text(lib.raw_request(
                    self.admin_port, "GET /ready HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n", 5))
            except OSError as error:
                last = str(error)
            if last.startswith("HTTP/1.1 200"):
                snapshot = lib.response_json(last.encode("utf-8"))
                pids = [worker["pid"] for worker in snapshot["workers"]]
                if snapshot.get("readyWorkers") == workers and replaced not in pids:
                    return snapshot
            time.sleep(0.05)
        raise AssertionError("the cluster did not become ready: %s\n%s" % (short(last), self.proc.log_tail()))


def bind_errors(address):
    """What a plain bind and an SO_REUSEADDR bind on `address` got, as another
    local program would try them: an errno name, or "bound"."""
    host, port = address.rsplit(":", 1)
    results = []
    for reuse_address in (False, True):
        candidate = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        try:
            if reuse_address:
                candidate.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
            candidate.bind((host, int(port)))
            candidate.listen(8)
            results.append("bound")
        except OSError as error:
            results.append(errno.errorcode.get(error.errno, str(error.errno)))
        finally:
            candidate.close()
    return results


def connect_error(address):
    host, port = address.rsplit(":", 1)
    try:
        socket.create_connection((host, int(port)), timeout=2).close()
        return "connected"
    except OSError as error:
        return errno.errorcode.get(error.errno, str(error))


def kill_and_wait(pid):
    os.kill(pid, signal.SIGKILL)
    deadline = time.monotonic() + 5
    while process_is_running(pid):
        ensure(time.monotonic() < deadline, "worker %d did not exit" % pid)
        time.sleep(0.02)


@test
def the_master_holds_the_task_pool_address_from_its_reservation_to_every_restart(context):
    # The master reserved the task pool's port with bind(:0), closed it and
    # let the task worker bind it after the boot: in between (the boot of the
    # application), and while a crashed task worker waited for its restart,
    # another local user could bind the port and get the task token with
    # every task (push-in/pam-team#239).
    cluster = PrivateAddressCluster(
        context, ["--workers", "1", "--task-workers", "1", "--restart-backoff", "2000"], "private-tasks")
    snapshot = cluster.wait_ready(2)
    probe = json.loads(cluster.get("/probe"))
    address = probe["tasks"]
    ensure(probe["boot"].startswith("refused:"), "the boot bound the task pool's address: %s" % probe)
    eq(cluster.get("/task"), "sserdda-etavirp", "a task before any restart")
    eq(bind_errors(address), ["EADDRINUSE", "EADDRINUSE"], "binds on the address the task worker serves")
    for restart in (1, 2):
        task_pid = next(worker["pid"] for worker in snapshot["workers"] if worker["pool"] == "tasks")
        kill_and_wait(task_pid)
        time.sleep(0.2)  # the master saw the exit; the restart waits for --restart-backoff
        eq(bind_errors(address), ["EADDRINUSE", "EADDRINUSE"], "binds while the task worker waits (restart %d)" % restart)
        eq(connect_error(address), "ECONNREFUSED", "a connection while no task worker serves (restart %d)" % restart)
        snapshot = cluster.wait_ready(2, replaced=task_pid)
        eq(cluster.get("/task"), "sserdda-etavirp", "a task after restart %d" % restart)
    tail = cluster.proc.log_tail(6000)
    ensure("private address" not in tail, "the master could not keep the address:\n%s" % tail)


@test
def the_master_holds_a_pool_address_while_its_only_worker_restarts(context):
    cluster = PrivateAddressCluster(
        context, ["--ingress-address", "127.0.0.1:@PORT@", "--pool", "web=1@*", "--restart-backoff", "2000"],
        "private-pool")
    snapshot = cluster.wait_ready(1)
    probe = json.loads(cluster.get("/probe"))
    eq(probe["pool"], "web", "the pool that answered")
    address = probe["listen"]
    eq(bind_errors(address), ["EADDRINUSE", "EADDRINUSE"], "binds on the address the pool worker serves")
    pid = snapshot["workers"][0]["pid"]
    kill_and_wait(pid)
    time.sleep(0.2)
    eq(bind_errors(address), ["EADDRINUSE", "EADDRINUSE"], "binds while the pool's only worker waits")
    cluster.wait_ready(1, replaced=pid)
    eq(json.loads(cluster.get("/probe"))["listen"], address, "the restarted worker's address")
