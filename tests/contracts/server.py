"""Ports of tests/server.rs (single-process server built on
tests/fixtures/server.php)."""

import base64
import hashlib
import http.client
import json
import os
import re
import shutil
import socket
import stat
import struct
import subprocess
import threading
import time

from lib import (Proc, Gap, Skip, c_core_refused, eq, ensure, first_line, fixture, free_port, poll_until,
                 raw_request, remove, require_vendor, response_json, run_threads, short, temporary_path, test, text)
import lib


class ServerProcess:
    def __init__(self, context, environment=None):
        require_vendor()
        self.port = free_port()
        env = {"PAM_TEST_PORT": str(self.port)}
        env.update(environment or {})
        self.proc = Proc([lib.BIN, fixture("server.php")], env=env, log_name="server")
        context.defer(self.proc.cleanup)
        self.wait_until_ready()

    def wait_until_ready(self):
        # Rust: TCP connect within 5 s; the harness gives a booting C server 15 s.
        deadline = time.monotonic() + 15
        while time.monotonic() < deadline:
            try:
                socket.create_connection(("127.0.0.1", self.port), timeout=1).close()
                return
            except OSError:
                pass
            if self.proc.exited():
                if c_core_refused(self.proc.log_tail()):
                    raise Gap(self.proc.log_tail(500).strip())
                raise AssertionError("Pam server stopped before accepting connections: %s" % self.proc.log_tail())
            time.sleep(0.02)
        raise AssertionError("Pam server did not accept connections in time: %s" % self.proc.log_tail())

    def http_request(self, request, timeout=30.0):
        return raw_request(self.port, request, timeout)


PING = "GET /ping HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n"


@test
def io_threads_variable_is_reported_once_and_the_server_still_serves(context):
    # PAM_IO_THREADS brought back separate I/O threads from 2.2.25 to 2.2.28;
    # the C core has none. The process that opens the listener says so once
    # (PAM-W002), a PAM_WORKERS cluster included (not once per worker), and
    # serves as usual. 0, the old inline default, and an empty value are what
    # the core does: no warning.
    for value, workers, warned in (("1", None, True), ("4", "2", True), ("0", None, False), ("", "2", False)):
        environment = {"PAM_IO_THREADS": value}
        if workers is not None:
            environment["PAM_WORKERS"] = workers
        server = ServerProcess(context, environment)
        case = "PAM_IO_THREADS=%r PAM_WORKERS=%s" % (value, workers)
        response = server.http_request(PING)
        ensure(first_line(response).startswith("HTTP/1.1 200"), "%s: /ping must answer: %s" % (case, short(response)))
        log = server.proc.log_tail(1 << 20)
        eq(log.count("[PAM-W002]"), 1 if warned else 0, "%s: PAM-W002 lines in %s" % (case, log))
        if warned:
            ensure("PAM_IO_THREADS has no effect since 2.2.29" in log and "Unset PAM_IO_THREADS" in log,
                   "%s: the warning and its fix: %s" % (case, log))
        server.proc.stop()


@test
def io_threads_warning_comes_before_a_busy_port_error(context):
    # PAM-W002 is about the environment, not the bind: when another program
    # holds the port, the warning still comes first, then PAM-E008 (exit 70).
    require_vendor()
    holder = socket.socket()
    holder.bind(("127.0.0.1", 0))
    holder.listen(1)
    context.defer(holder.close)
    port = holder.getsockname()[1]
    proc = Proc([lib.BIN, fixture("server.php")], env={"PAM_TEST_PORT": str(port), "PAM_IO_THREADS": "1"},
                log_name="server-port-busy")
    context.defer(proc.cleanup)
    ensure(poll_until(proc.exited, 15), "pam must stop when the port is busy: %s" % proc.log_tail())
    log = proc.log_tail(1 << 20)
    eq(proc.popen.returncode, 70, "exit code with the port busy: %s" % log)
    warning, error = log.find("[PAM-W002]"), log.find("[PAM-E008]")
    ensure(warning >= 0 and error > warning, "PAM-W002, then PAM-E008: %s" % log)
    eq(log.count("[PAM-W002]"), 1, "PAM-W002 lines in %s" % log)
    ensure("pam: serving" not in log, "no serving line on a busy port: %s" % log)


@test
def json_keeps_a_status_set_before_it_unless_given_one(context):
    # Response::json() used to reset the status to 200, so status(201)->json()
    # answered 200 while status(201)->send() kept 201.
    server = ServerProcess(context)
    for path, status, body in (
        ("/json-status/after-status", 201, {"created": True}),
        ("/json-status/argument", 201, {"created": True}),
        ("/json-status/argument-wins", 500, {"failed": True}),
        ("/json-status/default", 200, {"ok": True}),
    ):
        response = server.http_request("GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % path)
        status_line = first_line(response)
        ensure(status_line.startswith("HTTP/1.1 %d " % status), "%s: %s" % (path, status_line))
        ensure(b"content-type: application/json; charset=utf-8" in response.lower(), "%s: %s" % (path, short(response)))
        eq(response_json(response), body, path)


@test
def runtime_log_lines_carry_the_request_id_and_traceparent(context):
    # Telemetry::log() inside a request writes the request's PAM_REQUEST_ID and
    # PAM_TRACEPARENT, for each request of the worker, with or without a
    # client X-Request-Id and traceparent.
    server = ServerProcess(context)
    parent = "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01"
    for probe, extra in (("first", ""), ("client-id", "X-Request-Id: client-label-7\r\n"),
                         ("traced", "traceparent: %s\r\n" % parent), ("last", "")):
        response = server.http_request(
            "GET /telemetry-log?probe=%s HTTP/1.1\r\nHost: 127.0.0.1\r\n%sConnection: close\r\n\r\n" % (probe, extra)
        )
        ensure(response.startswith(b"HTTP/1.1 200 OK"), "%s: %s" % (probe, short(response)))
        body = response_json(response)
        ensure(isinstance(body.get("requestId"), str) and body["requestId"] != "", "%s: requestId %r" % (probe, body))
        ensure(isinstance(body.get("traceparent"), str) and body["traceparent"].startswith("00-"),
               "%s: traceparent %r" % (probe, body))
        if probe == "client-id":
            eq(body["requestId"], "client-label-7", "client X-Request-Id")
        if probe == "traced":
            ensure(body["traceparent"].split("-")[1] == parent.split("-")[1], "trace id kept: %r" % body)
        record = None
        for _ in range(50):
            for line in server.proc.log_tail(1 << 20).splitlines():
                start = line.find("{")
                if start >= 0 and ("pam-test: telemetry %s" % probe) in line:
                    record = json.loads(line[start:])
            if record is not None:
                break
            time.sleep(0.05)
        ensure(record is not None, "%s: no log line in %s" % (probe, server.proc.log_tail()))
        eq(record.get("requestId"), body["requestId"], "%s: requestId of the log line" % probe)
        eq(record.get("traceparent"), body["traceparent"], "%s: traceparent of the log line" % probe)


@test
def underscore_header_names_never_reach_server_variables(context):
    # x-forwarded_for would become HTTP_X_FORWARDED_FOR too and overwrite the
    # value the proxy set (audit M13). Names outside the fixed cache list
    # still map normally (audit B1), and server mode hides PHP errors (B4).
    server = ServerProcess(context)
    for index in range(80):
        response = server.http_request(
            "GET /server-headers HTTP/1.1\r\nHost: 127.0.0.1\r\nx-junk-%d: 1\r\nConnection: close\r\n\r\n" % index
        )
        ensure(
            response.startswith(b"HTTP/1.1 200 OK"),
            "x-junk-%d: unexpected status line (%d response bytes): %s" % (index, len(response), short(response)),
        )
    response = server.http_request(
        "GET /server-headers HTTP/1.1\r\nHost: 127.0.0.1\r\nX-Forwarded-For: 203.0.113.9\r\n"
        "X-Forwarded_For: 6.6.6.6\r\nX-Custom-Trace: abc\r\nUser-Agent: probe\r\nConnection: close\r\n\r\n"
    )
    ensure(response.startswith(b"HTTP/1.1 200 OK"), "unexpected status line: %s" % short(response))
    body = response_json(response)
    eq(body.get("forwardedFor"), "203.0.113.9", "forwardedFor")
    eq(body.get("custom"), "abc", "custom")
    eq(body.get("userAgent"), "probe", "userAgent")
    eq(body.get("displayErrors"), "0", "displayErrors")


@test
def enforces_buffered_and_streaming_response_limits(context):
    server = ServerProcess(
        context, {"PAM_TEST_MAX_RESPONSE_BYTES": str(4 * 1024), "PAM_TEST_MAX_RESPONSE_CHUNK_BYTES": "1024"}
    )
    buffered = server.http_request("GET /oversized-response HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
    ensure(buffered.startswith(b"HTTP/1.1 500"), "/oversized-response: %s" % short(buffered))
    ensure(b"o" * 1024 not in buffered, "/oversized-response leaked the body: %s" % short(buffered))

    chunk = server.http_request("GET /oversized-chunk HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
    ensure(chunk.startswith(b"HTTP/1.1 500"), "/oversized-chunk: %s" % short(chunk))
    ensure(b"c" * 1024 not in chunk, "/oversized-chunk leaked the chunk: %s" % short(chunk))

    total = server.http_request("GET /over-total-stream HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
    ensure(total.startswith(b"HTTP/1.1 200"), "/over-total-stream: %s" % short(total))
    body = total.split(b"\r\n\r\n", 1)[1]
    streamed = body.count(b"s")
    ensure(1 <= streamed <= 4 * 1024, "/over-total-stream streamed %d 's' bytes (expected 1..=4096)" % streamed)
    ensure(
        not total.endswith(b"0\r\n\r\n"),
        "an over-limit stream must terminate as an HTTP body error, not a clean last chunk: ...%r" % total[-80:],
    )


WORKER_STATE_PROBE = """<?php
declare(strict_types=1);
final class KeptSession
{
    public static mixed $ref = null;
}
\\Pam\\Http\\Server::create(static function (\\Pam\\Http\\Request $request, \\Pam\\Http\\Response $response) {
    if ($request->path === '/memory') {
        gc_collect_cycles();
        return $response->json([
            'memory' => memory_get_usage(),
            'keys' => count($_GET) + count($_POST),
            'opcache' => function_exists('opcache_get_status') && is_array(opcache_get_status(false)),
        ]);
    }
    if ($request->getQuery('start') !== null) {
        session_start();
        if ($request->getQuery('keep') !== null) {
            $_SESSION['secret'] = 'client-1';
            KeptSession::$ref = &$_SESSION;
        }
        if ($request->getQuery('close') !== null) {
            session_write_close();
        }
    }
    $wait = (int) $request->getQuery('wait', '0');
    if ($wait > 0) {
        \\Pam\\Async\\delay($wait / 1000);
    }
    // SID is deprecated since PHP 8.4: reading it raises E_DEPRECATED.
    return $response->json([
        'id' => session_id(),
        'sid' => defined('SID') ? @constant('SID') : null,
        'session' => isset($_SESSION),
        'kept' => KeptSession::$ref,
    ]);
})->listen((int) getenv('PAM_TEST_PORT'), '127.0.0.1');
"""


@test
def worker_requests_share_neither_the_sid_constant_nor_interned_input_keys(context):
    # One worker serves many requests inside one PHP request, so state that
    # PHP only clears in php_request_shutdown() outlives the request that made
    # it (FrankenPHP 1.14.2, GHSA-6ch7-hcgm-ch56 and GHSA-m453-c8jm-qhv7): ext/session's SID constant showed the previous client's
    # session ID, and without OPcache every unique query or form key stayed
    # in the request's interned strings (8 MiB per 100,000 keys). $_SESSION
    # is undefined until session_start(), as in php -S and FPM: CodeIgniter 4
    # writes a session in every HTML response when isset($_SESSION).
    port = free_port()
    script = temporary_path("worker-state.php")
    sessions = temporary_path("worker-state-sessions")
    os.mkdir(sessions)
    with open(script, "w") as handle:
        handle.write(WORKER_STATE_PROBE)
    context.defer(lambda: remove(script))
    context.defer(lambda: shutil.rmtree(sessions, ignore_errors=True))
    proc = Proc([lib.BIN, "-d", "opcache.enable=0", "-d", "opcache.enable_cli=0", "-d", "session.use_only_cookies=0",
                 "-d", "session.save_path=" + sessions, script],
                env={"PAM_TEST_PORT": str(port)}, log_name="worker-state")
    context.defer(proc.cleanup)
    deadline = time.monotonic() + 15
    while not _accepts(port):
        ensure(not proc.exited() and time.monotonic() < deadline, "the probe did not start: %s" % proc.log_tail())
        time.sleep(0.02)

    def get(path):
        response = lib.raw_request(port, "GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % path)
        ensure(response.startswith(b"HTTP/1.1 200"), "%s: %s" % (path, short(response)))
        return response_json(response)

    eq(get("/sid")["session"], False, "isset($_SESSION) in the first request, which started no session")
    opened = get("/sid?start=1")
    ensure(opened["id"] != "", "session_start() gave no ID: %r" % opened)
    eq(opened["sid"], "PHPSESSID=" + opened["id"], "SID of the request that started the session")
    eq(opened["session"], True, "isset($_SESSION) after session_start()")
    following = get("/sid")
    eq(following["sid"] or "", "", "SID of the next request, which started no session")
    eq(following["session"], False, "isset($_SESSION) in the next request, which started no session")

    # A reference to $_SESSION kept across requests (symfony/runtime resolves
    # its "session" argument to &$_SESSION once in worker mode) must not hold
    # the previous client's session data.
    eq(get("/sid?start=1&keep=1")["kept"], {"secret": "client-1"}, "kept reference in the request that set it")
    eq(get("/sid")["kept"] or [], [], "kept reference to $_SESSION in the next request")

    # The same when the request suspends: its session data leaves the kept
    # reference when it yields and when it ends after resuming.
    kept = {}

    def kept_suspended():
        kept["value"] = get("/sid?start=1&keep=1&close=1&wait=400")

    waiter = threading.Thread(target=kept_suspended)
    waiter.start()
    time.sleep(0.15)
    eq(get("/sid")["kept"] or [], [], "kept reference to $_SESSION while the request that set it is suspended")
    waiter.join(10)
    ensure("value" in kept, "the suspended request did not answer: %s" % proc.log_tail())
    eq(get("/sid")["kept"] or [], [], "kept reference to $_SESSION after the request that set it resumed")

    # A request that suspends keeps its own SID, whatever ran meanwhile.
    result = {}

    def suspended():
        result["value"] = get("/sid?start=1&close=1&wait=400")

    def sessionless():
        result["sessionless"] = get("/sid?wait=400")

    waiter = threading.Thread(target=suspended)
    waiter.start()
    time.sleep(0.15)
    other = get("/sid?start=1")
    eq(get("/sid")["session"], False, "isset($_SESSION) while another request with a session is suspended")
    waiter.join(10)
    ensure("value" in result, "the suspended request did not answer: %s" % proc.log_tail())
    ensure(other["id"] not in ("", result["value"]["id"]), "two clients, two IDs: %r %r" % (other, result))
    eq(result["value"]["sid"], "PHPSESSID=" + result["value"]["id"], "SID after the request resumed")
    eq(result["value"]["session"], True, "isset($_SESSION) after the request with a closed session resumed")
    eq(get("/sid")["sid"] or "", "", "SID after both requests")

    # A request without a session that suspends while another one starts a
    # session resumes without $_SESSION.
    waiter = threading.Thread(target=sessionless)
    waiter.start()
    time.sleep(0.15)
    eq(get("/sid?start=1")["session"], True, "isset($_SESSION) in the request that started a session")
    waiter.join(10)
    ensure("sessionless" in result, "the suspended request did not answer: %s" % proc.log_tail())
    eq(result["sessionless"]["session"], False, "isset($_SESSION) after a request without a session resumed")

    def memory(round_, kind):
        names = ["k%d_%d" % (round_, index) for index in range(500)]
        keys = "&".join(name + "=1" for name in names)
        if kind == "query":
            request = "GET /memory?%s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % keys
        elif kind == "form":
            request = ("POST /memory HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: application/x-www-form-urlencoded"
                       "\r\nContent-Length: %d\r\nConnection: close\r\n\r\n%s" % (len(keys), keys))
        else:
            # The transport streams multipart bodies and hands PHP the fields
            # urlencoded (14 MiB kept after these rounds).
            body = "".join('--b\r\nContent-Disposition: form-data; name="%s"\r\n\r\n1\r\n' % name
                           for name in names) + "--b--\r\n"
            request = ("POST /memory HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: multipart/form-data; boundary=b"
                       "\r\nContent-Length: %d\r\nConnection: close\r\n\r\n%s" % (len(body), body))
        if kind == "multipart-h2":
            # HTTP/2 does not stream multipart: parseMultipart() parses the
            # buffered body (another call site than the HTTP/1.1 stream).
            done = subprocess.run(
                [curl, "--silent", "--show-error", "--fail", "--http2-prior-knowledge",
                 "-H", "Content-Type: multipart/form-data; boundary=b", "--data-binary", "@-",
                 "http://127.0.0.1:%d/memory" % port],
                input=body.encode(), stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=30)
            ensure(done.returncode == 0, "round %d: curl exited %d: %s" % (round_, done.returncode, text(done.stderr)))
            state = json.loads(text(done.stdout))
            eq(state["opcache"], False, "OPcache must be off for this check")
            return state["memory"]
        response = lib.raw_request(port, request)
        ensure(response.startswith(b"HTTP/1.1 200"), "round %d: %s" % (round_, short(response)))
        state = response_json(response)
        eq(state["keys"], 500, "parsed keys in round %d" % round_)
        eq(state["opcache"], False, "OPcache must be off for this check")
        return state["memory"]

    curl = shutil.which("curl")
    kinds = ("query", "form", "multipart") + (("multipart-h2",) if curl is not None else ())
    for number, kind in enumerate(kinds):
        offset = 1000 * number
        for round_ in range(10):
            memory(offset + round_, kind)
        before = memory(offset + 10, kind)
        for round_ in range(11, 200):
            after = memory(offset + round_, kind)
        growth = after - before
        ensure(growth < 256 * 1024, "%s: %d bytes more after 95,000 unique keys" % (kind, growth))
    proc.stop()


SESSION_END_PROBE = '''<?php
declare(strict_types=1);
final class ProbeSessionHandler extends \\SessionHandler
{
    public static bool $slow = false;

    public function write(string $id, string $data): bool
    {
        \\Pam\\Observability\\Telemetry::log('info', 'pam-test: session write {uri}', [
            'uri' => $_SERVER['REQUEST_URI'] ?? null,
        ]);
        if (self::$slow) {
            self::$slow = false;
            // A save handler on an async client (Redis, a socket) waits here.
            \\Pam\\Async\\delay(0.6);
        }
        return parent::write($id, $data);
    }
}
final class DestructorProbe
{
    public function __destruct()
    {
        $_SESSION['destructor'] = $_SERVER['REQUEST_URI'] ?? null;
    }
}
session_set_save_handler(new ProbeSessionHandler(), true);
\\Pam\\Http\\Server::create(static function (\\Pam\\Http\\Request $request, \\Pam\\Http\\Response $response) {
    if ($request->path === '/ping') {
        return $response->json(['pong' => true]);
    }
    session_id((string) $request->getQuery('id'));
    session_start();
    if ($request->path === '/read') {
        return $response->json($_SESSION);
    }
    $_SESSION['value'] = $request->getQuery('v');
    ProbeSessionHandler::$slow = $request->getQuery('slow') !== null;
    if ($request->path === '/destructor') {
        // What the handler returns stays with the request until its end.
        $response->json(['saved' => $_SESSION['value']]);
        return new DestructorProbe();
    }
    return $response->json(['saved' => $_SESSION['value']]);
})->listen((int) getenv('PAM_TEST_PORT'), '127.0.0.1');
'''


@test
def the_session_is_written_inside_the_request_after_its_objects_are_destroyed(context):
    # At the end of a request, its objects are destroyed first, while the
    # request's superglobals and session are there (as under FPM), and then the
    # session is written in the request's Fiber: a save handler logs with the
    # request's ID and traceparent, and one that waits on async I/O suspends
    # its request instead of blocking the worker.
    port = free_port()
    script = temporary_path("session-end.php")
    sessions = temporary_path("session-end-sessions")
    os.mkdir(sessions)
    with open(script, "w") as handle:
        handle.write(SESSION_END_PROBE)
    context.defer(lambda: remove(script))
    context.defer(lambda: shutil.rmtree(sessions, ignore_errors=True))
    proc = Proc([lib.BIN, "-d", "session.save_path=" + sessions, script],
                env={"PAM_TEST_PORT": str(port), "PAM_WORKERS": "1"}, log_name="session-end")
    context.defer(proc.cleanup)
    deadline = time.monotonic() + 15
    while not _accepts(port):
        ensure(not proc.exited() and time.monotonic() < deadline, "the probe did not start: %s" % proc.log_tail())
        time.sleep(0.02)

    def get(path, extra=""):
        response = lib.raw_request(
            port, "GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\n%sConnection: close\r\n\r\n" % (path, extra))
        ensure(response.startswith(b"HTTP/1.1 200"), "%s: %s" % (path, short(response)))
        return response

    parent = "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01"
    get("/save?id=pamsessionlog1&v=log", "X-Request-Id: session-log-7\r\ntraceparent: %s\r\n" % parent)
    record = None
    for _ in range(50):
        for line in proc.log_tail(1 << 20).splitlines():
            start = line.find("{")
            if start >= 0 and "pam-test: session write /save?id=pamsessionlog1" in line:
                record = json.loads(line[start:])
        if record is not None:
            break
        time.sleep(0.05)
    ensure(record is not None, "no log line from the save handler in %s" % proc.log_tail())
    eq(record.get("requestId"), "session-log-7", "requestId of the save handler's log line")
    ensure(isinstance(record.get("traceparent"), str) and record["traceparent"].split("-")[1] == parent.split("-")[1],
           "traceparent of the save handler's log line: %r" % record)

    slow = {}

    def save_slowly():
        started = time.monotonic()
        get("/save?id=pamsessionslow1&v=slow&slow=1")
        slow["seconds"] = time.monotonic() - started

    writer = threading.Thread(target=save_slowly)
    writer.start()
    time.sleep(0.15)
    started = time.monotonic()
    get("/ping")
    waited = time.monotonic() - started
    writer.join(10)
    ensure("seconds" in slow, "the request with the slow save handler did not answer: %s" % proc.log_tail())
    ensure(waited < 0.3, "a request waited %.0f ms for another request's session write" % (waited * 1000))
    eq(response_json(get("/read?id=pamsessionslow1")).get("value"), "slow", "session written by the slow handler")

    get("/destructor?id=pamsessiondtor1&v=dtor")
    eq(response_json(get("/read?id=pamsessiondtor1")),
       {"value": "dtor", "destructor": "/destructor?id=pamsessiondtor1&v=dtor"},
       "session written by a destructor of what the handler returned")
    proc.stop()


PARSE_BAILOUT_PROBE = """<?php
function retained(callable $parse, string $prefix): int
{
    $input = implode('&', array_map(static fn (int $i): string => $prefix . $i . '=1', range(1, 900)));
    gc_collect_cycles();
    $before = memory_get_usage();
    $parse($input);
    gc_collect_cycles();
    return memory_get_usage() - $before;
}
$plain = static function (string $input): void { parse_str($input, $parsed); };
echo 'native=', retained(static fn (string $input) => pam_native_parse_str($input), 'n'), "\\n";
echo 'before=', retained($plain, 'b'), "\\n";
register_shutdown_function(static function () use ($plain): void {
    echo 'after=', retained($plain, 'a'), "\\n";
});
// A fatal error inside the warning's error handler unwinds through the parse.
set_error_handler(static function (): bool { set_time_limit(1); while (true) {} });
pam_native_parse_str(implode('&', array_map(static fn (int $i): string => 'v' . $i . '=1', range(1, 1001))));
"""


HUGE_WAIT_PROBE = """<?php
declare(strict_types=1);
\\Pam\\Http\\Server::create(static function (\\Pam\\Http\\Request $request, \\Pam\\Http\\Response $response) {
    $seconds = match ($request->getQuery('s')) {
        'huge' => 1e15,
        'max' => PHP_FLOAT_MAX,
        'nan' => NAN,
        default => 0.01,
    };
    [$socket, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($request->path === '/readable' && $seconds === 0.01) {
        fwrite($peer, 'x'); // readable() throws when its timeout passes
    }
    match ($request->path) {
        '/delay' => \\Pam\\Async\\delay($seconds),
        '/readable' => \\Pam\\Async\\readable($socket, $seconds),
        '/socket' => \\Pam\\Async\\socketReady($socket, (int) pam_native_stream_fd($socket), false, microtime(true) + $seconds),
        default => null,
    };
    return $response->json(['waited' => $request->path]);
})->listen((int) getenv('PAM_TEST_PORT'), '127.0.0.1', ['requestTimeoutMs' => 300]);
"""


@test
def waits_past_the_int_range_raise_no_warning_and_end_at_the_request_timeout(context):
    # A wait in seconds becomes whole microseconds for the C core. PHP 8.5
    # warns when a float outside the int range goes through (int), and the
    # cast result means nothing: delay(1e15) logged "float
    # 1.0E+21 is not representable as an int". Huge waits now saturate, end
    # at requestTimeoutMs, and leave the worker serving.
    port = free_port()
    script = temporary_path("huge-wait.php")
    with open(script, "w") as handle:
        handle.write(HUGE_WAIT_PROBE)
    context.defer(lambda: remove(script))
    proc = Proc([lib.BIN, script], env={"PAM_TEST_PORT": str(port)}, log_name="huge-wait")
    context.defer(proc.cleanup)
    deadline = time.monotonic() + 15
    while not _accepts(port):
        ensure(not proc.exited() and time.monotonic() < deadline, "the probe did not start: %s" % proc.log_tail())
        time.sleep(0.02)

    def status(target):
        response = lib.raw_request(port, "GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % target)
        return first_line(response)

    for path in ("/delay", "/readable", "/socket"):
        eq(status(path + "?s=short"), "HTTP/1.1 200 OK", path + " with a short wait")
        for value in ("huge", "max", "nan"):
            started = time.monotonic()
            eq(status("%s?s=%s" % (path, value)), "HTTP/1.1 504 Gateway Timeout", "%s?s=%s" % (path, value))
            ensure(time.monotonic() - started < 5, "%s?s=%s outlived requestTimeoutMs" % (path, value))
    eq(status("/ping"), "HTTP/1.1 200 OK", "the worker after the timed-out waits")
    log = proc.log_tail(1 << 20)
    ensure("Warning" not in log and "not representable" not in log, "warnings in the worker log: %s" % log)


@test
def native_parse_str_gives_the_engine_its_interning_back_after_a_bailout(context):
    # pam_native_parse_str() swaps the engine's zend_string_init_interned for
    # the call. A fatal error raised while it runs (a timeout
    # in the max_input_vars warning's error handler) must not leave the swap
    # in place for the rest of the process: compiled code expects interned
    # names. Without OPcache, parse_str() keeps its keys interned (memory
    # stays allocated) and pam_native_parse_str() does not.
    script = temporary_path("parse-bailout.php")
    with open(script, "w") as handle:
        handle.write(PARSE_BAILOUT_PROBE)
    context.defer(lambda: remove(script))
    _, stdout, stderr = lib.run_pam(["-d", "opcache.enable=0", "-d", "opcache.enable_cli=0", script], timeout=30)
    values = dict(line.split("=", 1) for line in stdout.decode().split() if "=" in line)
    ensure("Maximum execution time" in stdout.decode() + stderr.decode(), "no timeout: %r %r" % (stdout, stderr))
    eq(int(values.get("native", -1)), 0, "pam_native_parse_str() kept memory: %r" % values)
    ensure(int(values.get("before", 0)) > 0, "parse_str() kept nothing before the bailout: %r" % values)
    # Without the engine's handler back, parse_str() would keep nothing here either.
    ensure(int(values.get("after", 0)) > 0, "parse_str() kept nothing after the bailout: %r" % values)


OUTPUT_PARK_PROBE = """<?php
$log = [];
ob_start();
ob_start(static fn (string $buffer): string => strtoupper($buffer));
echo 'upper;';
ob_start();
echo 'inner;';
$log[] = 'park=' . pam_native_output_park('a', 1);
$log[] = 'level=' . ob_get_level();
$log[] = 'again=' . pam_native_output_park('a', 0);
$log[] = 'above=' . pam_native_output_park('b', 5);
$log[] = 'unpark=' . pam_native_output_unpark('a');
$log[] = 'levels=' . implode(',', array_column(ob_get_status(true), 'level'));
ob_end_flush();
ob_end_flush();
$log[] = 'base=' . ob_get_clean();
$log[] = 'unpark-again=' . pam_native_output_unpark('a');
ob_start();
echo 'dropped';
$log[] = 'park-drop=' . pam_native_output_park('d', 0);
pam_native_output_drop('d');
pam_native_sapi_capture(true);
echo 'captured;';
$captured = pam_native_sapi_capture(false);
$log[] = 'sapi=' . $captured . pam_native_sapi_capture(false);
echo implode("\\n", $log), "\\n";
// Parked when the process ends: freed with the request, never flushed.
ob_start(static fn (string $buffer): string => 'flushed-at-exit');
echo 'parked-at-exit';
pam_native_output_park('exit', 0);
"""


@test
def native_output_park_moves_whole_handlers_off_and_back_on_the_stack(context):
    # pam_native_output_park()/unpark() keep a suspended request's output
    # buffers (contents and callbacks) away from the requests that run while
    # it waits; pam_native_sapi_capture() takes what reaches
    # the SAPI writer during a dispatch step.
    script = temporary_path("output-park.php")
    with open(script, "w") as handle:
        handle.write(OUTPUT_PARK_PROBE)
    context.defer(lambda: remove(script))
    code, stdout, stderr = lib.run_pam([script], timeout=30)
    eq(code, 0, "exit status: %r" % stderr)
    eq(
        stdout.decode().splitlines(),
        [
            "park=2",
            "level=1",
            "again=-1",
            "above=0",
            "unpark=2",
            "levels=0,1,2",
            "base=UPPER;INNER;",
            "unpark-again=0",
            "park-drop=1",
            "sapi=captured;",
        ],
        "stdout: %r stderr: %r" % (stdout, stderr),
    )


@test
def bounds_request_bodies_held_by_php_to_the_worker_memory_limit(context):
    # Every PHP request of a worker shares one memory_limit, and a fatal
    # "Allowed memory size exhausted" recycles the worker with every request
    # in flight. Bodies held by suspended requests must not get there.
    size = 2 * 1024 * 1024
    server = ServerProcess(
        context,
        {
            "PAM_TEST_MAX_BODY_BYTES": "2097152",
            "PAM_TEST_BODY_READ_TIMEOUT": "10000",
            "PAM_INI_ENTRIES": "memory_limit=48M\n",
        },
    )
    barrier = threading.Barrier(30)
    payload = b"x" * size
    head = (
        "POST /async-body HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: %d\r\nConnection: close\r\n\r\n" % size
    ).encode()

    def client():
        barrier.wait()
        stream = socket.create_connection(("127.0.0.1", server.port), timeout=30)
        stream.settimeout(30)
        chunks = []
        try:
            try:
                stream.sendall(head)
                stream.sendall(payload)
            except OSError:
                pass
            try:
                while True:
                    data = stream.recv(65536)
                    if not data:
                        break
                    chunks.append(data)
            except OSError:
                pass
        finally:
            stream.close()
        return b"".join(chunks)

    for response in run_threads([client] * 30, timeout=120):
        line = first_line(response)
        ensure(
            line in ("HTTP/1.1 200 OK", "HTTP/1.1 503 Service Unavailable"),
            "a request failed instead of waiting or being shed: %s" % short(response),
        )
        if line.endswith("200 OK"):
            eq(response_json(response).get("size"), size, "size seen by PHP")
    response = server.http_request(PING)
    ensure(response.startswith(b"HTTP/1.1 200 OK"), "worker must survive: %s" % short(response))


FAIL_FCHOWN = r"""
#include <errno.h>
#include <sys/types.h>

/* fchown() fails as it does for a writer outside the file's group. */
int fchown(int fd, uid_t owner, gid_t group)
{
    (void) fd;
    (void) owner;
    (void) group;
    errno = EPERM;
    return -1;
}
"""

ATOMIC_WRITE_SERVER = r"""<?php
declare(strict_types=1);

use Pam\Filesystem\File;
use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

Server::create(static function (Request $request, Response $response): Response {
    File::write((string) getenv('PAM_TEST_TARGET'), 'new');
    return $response->send('written');
})->listen((int) getenv('PAM_TEST_PORT'));
"""


def _group_to_give():
    """A supplementary group, other than the effective one, that this user can give a file to."""
    for group in os.getgroups():
        if group == os.getegid():
            continue
        probe = temporary_path("group-probe")
        open(probe, "w").close()
        try:
            os.chown(probe, -1, group)
            return group
        except OSError:
            pass
        finally:
            remove(probe)
    return None


@test
def atomic_file_write_keeps_the_group_or_drops_its_bits(context):
    """An atomic File::write renames a new inode over the file, and the new
    inode gets the writer's group. The replaced file keeps its group when the
    writer belongs to it; otherwise it loses its group bits, so a 0640 file of
    another group does not turn readable by the writer's own group."""
    group = _group_to_give()
    if group is None:
        raise Skip("no supplementary group this user can give a file to")
    compiler = shutil.which("cc")
    ensure(compiler is not None, "a C compiler (cc) builds the fchown shim")
    directory = temporary_path("atomic-group")
    os.makedirs(directory)
    context.defer(lambda: remove(directory))
    source = os.path.join(directory, "shim.c")
    with open(source, "w") as handle:
        handle.write(FAIL_FCHOWN)
    shim = os.path.join(directory, "shim.so")
    built = subprocess.run([compiler, "-shared", "-fPIC", "-o", shim, source], capture_output=True, text=True)
    ensure(built.returncode == 0, "shim build: %s" % built.stderr)
    script = os.path.join(directory, "server.php")
    with open(script, "w") as handle:
        handle.write(ATOMIC_WRITE_SERVER)
    for name, preload, expected_group, expected_mode in (
        ("member", None, group, 0o640),
        ("outsider", shim, os.getegid(), 0o600),
    ):
        path = os.path.join(directory, name)
        with open(path, "w") as handle:
            handle.write("old")
        os.chown(path, -1, group)
        os.chmod(path, 0o640)
        port = free_port()
        environment = {"PAM_TEST_PORT": str(port), "PAM_TEST_TARGET": path}
        if preload is not None:
            environment["LD_PRELOAD"] = preload
        server = Proc([lib.BIN, script], env=environment, log_name="atomic-group-" + name)
        context.defer(server.cleanup)
        poll_until(lambda: _accepts(port) or server.exited(), 15)
        response = raw_request(port, PING)
        ensure(first_line(response).startswith("HTTP/1.1 200"),
               "%s: %s %s" % (name, short(response), server.log_tail()))
        server.stop()
        with open(path) as handle:
            eq(handle.read(), "new", "%s: contents" % name)
        info = os.stat(path)
        eq((info.st_gid, oct(stat.S_IMODE(info.st_mode))), (expected_group, oct(expected_mode)),
           "%s: group and mode" % name)
    eq([entry for entry in os.listdir(directory) if ".pam-" in entry], [], "temporary files left behind")


def _accepts(port):
    try:
        socket.create_connection(("127.0.0.1", port), timeout=1).close()
        return True
    except OSError:
        return False


@test
def client_request_ids_never_collide_inside_the_worker(context):
    # The X-Request-Id a client sends is only a correlation label: two
    # in-flight requests carrying the same value must both be served, keep
    # that label, and leave the worker running.
    server = ServerProcess(context)
    barrier = threading.Barrier(2)

    def client(index):
        body = "same-id-%d" % index
        barrier.wait()
        if index == 1:
            time.sleep(0.015)
        response = server.http_request(
            "POST /async-context HTTP/1.1\r\nHost: 127.0.0.1\r\nX-Request-Id: shared-client-id\r\n"
            "Content-Length: %d\r\nConnection: close\r\n\r\n%s" % (len(body), body)
        )
        return body, response

    for body, response in run_threads([lambda: client(0), lambda: client(1)]):
        ensure(response.startswith(b"HTTP/1.1 200 OK"), "%s: %s" % (body, short(response)))
        payload = response_json(response)
        eq(payload.get("bodyAfter"), body, "bodyAfter")
        eq(payload.get("requestIdBefore"), "shared-client-id", "requestIdBefore")
        eq(payload.get("requestIdAfter"), "shared-client-id", "requestIdAfter")
    response = server.http_request(PING)
    ensure(response.startswith(b"HTTP/1.1 200 OK"), "worker must survive: %s" % short(response))


@test
def pauses_accepting_past_the_connection_limit(context):
    # Idle connections must not run a worker out of descriptors: past the
    # limit new connections wait in the kernel queue (audit B2).
    server = ServerProcess(context, {"PAM_TEST_MAX_CONNECTIONS": "2"})
    idle = [socket.create_connection(("127.0.0.1", server.port), timeout=5) for _ in range(2)]
    time.sleep(0.2)
    waiting = socket.create_connection(("127.0.0.1", server.port), timeout=5)
    try:
        waiting.sendall(b"GET /client-ip HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
        waiting.settimeout(0.5)
        try:
            data = waiting.recv(1)
        except OSError:
            data = None  # Rust: read() is Err (timed out)
        ensure(
            data is None,
            "a third connection was served past the limit (read returned %r instead of timing out)" % data,
        )
        for stream in idle:
            stream.close()
        waiting.settimeout(5)
        chunks = []
        while True:
            chunk = waiting.recv(65536)
            if not chunk:
                break
            chunks.append(chunk)
        response = b"".join(chunks)
        ensure(response.startswith(b"HTTP/1.1 200 OK"), "unexpected status line: %s" % short(response))
    finally:
        waiting.close()
        for stream in idle:
            stream.close()


@test
def socket_waits_suspend_the_request_and_time_out(context):
    server = ServerProcess(context)
    response = server.http_request(
        "GET /socket-ready?sleep=50&timeout=2 HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n"
    )
    ensure(response.startswith(b"HTTP/1.1 200 OK"), short(response))
    payload = response_json(response)
    eq(payload.get("ready"), True, "ready (sleep=50, timeout=2)")
    eq(payload.get("payload"), "socket-ready", "payload")

    response = server.http_request(
        "GET /socket-ready?sleep=1500&timeout=0.1 HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n"
    )
    ensure(response.startswith(b"HTTP/1.1 200 OK"), short(response))
    payload = response_json(response)
    eq(payload.get("ready"), False, "ready (sleep=1500, timeout=0.1)")
    elapsed = float(payload["elapsedMs"])
    ensure(90.0 <= elapsed < 600.0, "elapsedMs=%s, expected 90..600: %s" % (elapsed, short(response)))

    # Waiting requests do not hold the worker: 8 x 300 ms waits overlap.
    started = time.monotonic()
    request = "GET /socket-ready?sleep=300&timeout=3 HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n"
    for response in run_threads([lambda: server.http_request(request)] * 8):
        eq(response_json(response).get("ready"), True, "ready (sleep=300)")
    elapsed = time.monotonic() - started
    ensure(elapsed < 1.5, "8 x 300 ms socket waits were serialized: %.3fs (limit 1.5s)" % elapsed)


TIMER_AFTER_WORK_PROBE = """<?php
declare(strict_types=1);
\\Pam\\Http\\Server::create(static function (\\Pam\\Http\\Request $request, \\Pam\\Http\\Response $response) {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    // Run the rest after a resume: the server reads the clock before it
    // resumes PHP and not again before PHP suspends.
    \\Pam\\Async\\delay(0.001);
    // Spin the CPU first: the event loop does not run while PHP works.
    $busy = (int) $request->getQuery('busy', '0');
    $until = hrtime(true) + $busy * 1_000_000;
    while (hrtime(true) < $until) {
    }
    $started = hrtime(true);
    if ($request->path === '/socket') {
        $descriptor = pam_native_stream_fd($pair[0]);
        $ready = \\Pam\\Async\\socketReady($pair[0], is_int($descriptor) ? $descriptor : -1, false, microtime(true) + 0.05);
    } elseif ($request->path === '/yield') {
        // A zero delay is already due: it yields without waiting for the next millisecond.
        for ($i = 0; $i < 20; $i++) {
            \\Pam\\Async\\delay(0);
        }
        $ready = false;
    } elseif ($request->path === '/process') {
        $ready = \\Pam\\Process\\Command::run(['sleep', '5'], '', 0.05)->kind->name;
    } else {
        \\Pam\\Async\\delay(0.05);
        $ready = false;
    }
    $elapsed = (hrtime(true) - $started) / 1e6;
    fclose($pair[0]);
    fclose($pair[1]);
    return $response->json(['elapsedMs' => $elapsed, 'ready' => $ready]);
})->listen((int) getenv('PAM_TEST_PORT'), '127.0.0.1');
"""


@test
def timers_never_fire_early_after_synchronous_php_work(context):
    # The loop clock is read once per iteration, so a timer armed after PHP
    # ran for 20 ms used to start counting 20 ms in the past.
    port = free_port()
    script = temporary_path("timer-after-work.php")
    with open(script, "w") as handle:
        handle.write(TIMER_AFTER_WORK_PROBE)
    context.defer(lambda: remove(script))
    proc = Proc([lib.BIN, script], env={"PAM_TEST_PORT": str(port)}, log_name="timer-after-work")
    context.defer(proc.cleanup)
    deadline = time.monotonic() + 15
    while not _accepts(port):
        ensure(not proc.exited() and time.monotonic() < deadline, "the probe did not start: %s" % proc.log_tail())
        time.sleep(0.02)
    for path, outcome in (("/delay", False), ("/socket", False), ("/process", "TimedOut")):
        for busy in (20, 40, 5, 0):
            for _ in range(3):
                response = lib.raw_request(
                    port, "GET %s?busy=%d HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % (path, busy))
                ensure(response.startswith(b"HTTP/1.1 200"), "%s?busy=%d: %s" % (path, busy, short(response)))
                payload = response_json(response)
                eq(payload["ready"], outcome, "%s?busy=%d outcome" % (path, busy))
                elapsed = float(payload["elapsedMs"])
                ensure(50.0 <= elapsed < 1000.0,
                       "%s?busy=%d waited %.2f ms for a 50 ms timeout (expected 50..1000)" % (path, busy, elapsed))
    # Rounding a zero delay up to the next millisecond made each delay(0)
    # cost ~1 ms: 20 of them must stay far below 20 ms.
    for busy in (20, 0):
        for _ in range(3):
            response = lib.raw_request(
                port, "GET /yield?busy=%d HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % busy)
            ensure(response.startswith(b"HTTP/1.1 200"), "/yield?busy=%d: %s" % (busy, short(response)))
            elapsed = float(response_json(response)["elapsedMs"])
            ensure(elapsed < 10.0, "/yield?busy=%d: 20 x delay(0) took %.2f ms (expected < 10)" % (busy, elapsed))


def _fake_server(handler):
    listener = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    listener.bind(("127.0.0.1", 0))
    listener.listen(4)
    listener.settimeout(20)
    result = {"error": None}

    def run():
        try:
            stream, _ = listener.accept()
            stream.settimeout(2)
            try:
                handler(stream)
            finally:
                stream.close()
        except BaseException as error:  # noqa: BLE001
            result["error"] = error
        finally:
            listener.close()

    thread = threading.Thread(target=run, daemon=True)
    thread.start()
    return listener.getsockname()[1], thread, result


def _join_fake(thread, result, what):
    thread.join(25)
    ensure(not thread.is_alive(), "%s never finished" % what)
    if result["error"] is not None:
        error = result["error"]
        if isinstance(error, AssertionError):
            raise error
        raise AssertionError("%s failed: %r" % (what, error))


def _owner_yield_check(server, path, what):
    responses = {}

    def slow():
        responses["slow"] = server.http_request(
            "GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % path
        )

    thread = threading.Thread(target=slow, daemon=True)
    thread.start()
    time.sleep(0.03)
    started = time.monotonic()
    ping = server.http_request(PING)
    elapsed = time.monotonic() - started
    ensure(ping.startswith(b"HTTP/1.1 200"), short(ping))
    ensure(elapsed < 0.08, "%s blocked the PHP owner for %.1f ms (limit 80 ms)" % (what, elapsed * 1000))
    thread.join(30)
    ensure(not thread.is_alive(), "%s never answered" % path)
    return responses["slow"]


@test
def redis_client_yields_the_php_owner_while_waiting_for_responses(context):
    def fake_redis(stream):
        request = b""
        while b"fixture-key" not in request:
            chunk = stream.recv(256)
            ensure(len(chunk) > 0, "Redis client closed before sending its pipeline")
            request += chunk
        textual = text(request)
        ensure("PING" in textual, textual)
        ensure("fixture-key" in textual, textual)
        time.sleep(0.12)
        stream.sendall(b"+PONG\r\n$5\r\n")
        time.sleep(0.01)
        stream.sendall(b"value\r\n")

    redis_port, thread, result = _fake_server(fake_redis)
    server = ServerProcess(context, {"PAM_TEST_REDIS_PORT": str(redis_port)})
    response = _owner_yield_check(server, "/redis", "Redis I/O")
    eq(response_json(response).get("responses"), ["PONG", "value"], "pipeline responses")
    _join_fake(thread, result, "fake Redis")


@test
def http_client_yields_the_php_owner_while_waiting_for_an_upstream(context):
    def fake_upstream(stream):
        request = b""
        while b"\r\n\r\n" not in request:
            chunk = stream.recv(256)
            ensure(len(chunk) > 0, "HTTP client closed before sending headers")
            request += chunk
        ensure(request.startswith(b"GET /upstream HTTP/1.1"), text(request))
        time.sleep(0.12)
        stream.sendall(b"HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nhello")

    upstream_port, thread, result = _fake_server(fake_upstream)
    server = ServerProcess(context, {"PAM_TEST_HTTP_UPSTREAM_PORT": str(upstream_port)})
    response = _owner_yield_check(server, "/http-client-slow", "upstream HTTP I/O")
    eq(response_json(response).get("body"), "hello", "upstream body")
    _join_fake(thread, result, "fake upstream")


@test
def isolated_database_pool_yields_and_keeps_blocking_pdo_outside_the_worker(context):
    # A throwaway SQLite file in the temp dir; no real database is touched.
    database = temporary_path("isolated-pdo") + ".sqlite"
    context.defer(lambda: remove(database))
    server = ServerProcess(context, {"PAM_TEST_ISOLATED_DATABASE": database})
    response = _owner_yield_check(server, "/isolated-database", "isolated PDO")
    ensure(response.startswith(b"HTTP/1.1 200"), short(response))
    eq(response_json(response).get("total"), 45000150000, "total")


# --------------------------------------------------------------------------
# Remaining tests/server.rs ports.

METRICS = "GET /metrics HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n"


def _get(path, extra=""):
    return "GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\n%sConnection: close\r\n\r\n" % (path, extra)


def _read_until_close_or_timeout(stream):
    """Like Rust's `let _ = stream.read_to_string(..)` with a read timeout:
    whatever arrived before the close or the timeout."""
    chunks = []
    try:
        while True:
            data = stream.recv(65536)
            if not data:
                break
            chunks.append(data)
    except OSError:
        pass
    return b"".join(chunks)


class WebSocketHttpError(AssertionError):
    """tungstenite::Error::Http: the upgrade was answered with another status."""

    def __init__(self, status, raw):
        AssertionError.__init__(self, "WebSocket upgrade answered %d: %s" % (status, short(raw)))
        self.status = status


class WebSocket:
    """A minimal RFC 6455 client behaving like tungstenite::connect for what
    tests/server.rs used: masked client frames, Host with the port, a
    non-101 answer raises WebSocketHttpError (tungstenite::Error::Http)."""

    def __init__(self, port, target="/ws", headers=(), timeout=10.0):
        key = base64.b64encode(os.urandom(16)).decode()
        lines = [
            "GET %s HTTP/1.1" % target,
            "Host: 127.0.0.1:%d" % port,
            "Connection: Upgrade",
            "Upgrade: websocket",
            "Sec-WebSocket-Version: 13",
            "Sec-WebSocket-Key: " + key,
        ]
        lines.extend("%s: %s" % (name, value) for name, value in headers)
        self.stream = socket.create_connection(("127.0.0.1", port), timeout=timeout)
        self.stream.settimeout(timeout)
        self.stream.sendall(("\r\n".join(lines) + "\r\n\r\n").encode("latin-1"))
        data = b""
        while b"\r\n\r\n" not in data:
            chunk = self.stream.recv(65536)
            if not chunk:
                self.stream.close()
                raise AssertionError("connection closed during the WebSocket upgrade: %r" % data)
            data += chunk
        head, self.buffer = data.split(b"\r\n\r\n", 1)
        head_lines = head.decode("latin-1").split("\r\n")
        self.status = int(head_lines[0].split(" ")[1])
        if self.status != 101:
            self.stream.close()
            raise WebSocketHttpError(self.status, data)
        expected = base64.b64encode(hashlib.sha1(key.encode() + b"258EAFA5-E914-47DA-95CA-C5AB0DC85B11").digest())
        accept = None
        for line in head_lines[1:]:
            name, _, value = line.partition(":")
            if name.strip().lower() == "sec-websocket-accept":
                accept = value.strip()
        ensure(accept == expected.decode(), "bad Sec-WebSocket-Accept: %r" % head)

    def set_timeout(self, timeout):
        self.stream.settimeout(timeout)

    def _exact(self, size):
        while len(self.buffer) < size:
            chunk = self.stream.recv(65536)
            if not chunk:
                raise ConnectionError("the WebSocket connection closed")
            self.buffer += chunk
        data, self.buffer = self.buffer[:size], self.buffer[size:]
        return data

    def _frame(self):
        first, second = self._exact(2)
        length = second & 0x7F
        if length == 126:
            length = struct.unpack("!H", self._exact(2))[0]
        elif length == 127:
            length = struct.unpack("!Q", self._exact(8))[0]
        mask = self._exact(4) if second & 0x80 else None
        payload = self._exact(length)
        if mask:
            payload = bytes(byte ^ mask[index % 4] for index, byte in enumerate(payload))
        return bool(first & 0x80), first & 0x0F, payload

    def send(self, opcode, payload):
        if isinstance(payload, str):
            payload = payload.encode("utf-8")
        length = len(payload)
        if length < 126:
            head = struct.pack("!BB", 0x80 | opcode, 0x80 | length)
        elif length < 65536:
            head = struct.pack("!BBH", 0x80 | opcode, 0x80 | 126, length)
        else:
            head = struct.pack("!BBQ", 0x80 | opcode, 0x80 | 127, length)
        mask = os.urandom(4)
        self.stream.sendall(head + mask + bytes(byte ^ mask[index % 4] for index, byte in enumerate(payload)))

    def send_text(self, value):
        self.send(0x1, value)

    def send_binary(self, value):
        self.send(0x2, value)

    def read(self):
        """('text', str) | ('binary', bytes) | ('close', payload); raises on
        a transport error (tungstenite's Err)."""
        message, kind = b"", None
        while True:
            fin, opcode, payload = self._frame()
            if opcode == 0x9:
                self.send(0xA, payload)
                continue
            if opcode == 0xA:
                continue
            if opcode == 0x8:
                return "close", payload
            if opcode in (0x1, 0x2):
                kind = "text" if opcode == 0x1 else "binary"
            message += payload
            if fin:
                return kind, (message.decode("utf-8") if kind == "text" else message)

    def read_event(self):
        kind, value = self.read()
        eq(kind, "text", "WebSocket message kind")
        return json.loads(value)

    def close(self):
        try:
            self.send(0x8, b"")
        except OSError:
            pass

    def drop(self):
        try:
            self.stream.close()
        except OSError:
            pass


def _closed_or_error(websocket):
    """matches!(socket.read(), Ok(Message::Close(_)) | Err(_))"""
    try:
        kind, value = websocket.read()
    except (OSError, ValueError):
        return True
    return kind == "close" or AssertionError("expected a close or an error, got %s %r" % (kind, value))


def _upgrade_status(port, target="/ws", headers=()):
    try:
        websocket = WebSocket(port, target, headers)
    except WebSocketHttpError as error:
        return error.status
    websocket.drop()
    return 101


def _connect_websocket(port):
    websocket = WebSocket(port)
    eq(websocket.status, 101, "upgrade status")
    websocket.set_timeout(2)
    return websocket, websocket.read_event()


@test
def streams_chunks_while_php_blocks_between_them(context):
    server = ServerProcess(context)
    stream = socket.create_connection(("127.0.0.1", server.port), timeout=10)
    stream.settimeout(10)
    started = time.monotonic()
    first_chunk = None
    received = b""
    try:
        stream.sendall(b"GET /stream-blocking HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
        while True:
            data = stream.recv(4096)
            if not data:
                break
            received += data
            if first_chunk is None and b"first-chunk" in received:
                first_chunk = time.monotonic() - started
    finally:
        stream.close()
    complete = time.monotonic() - started
    ensure(received.startswith(b"HTTP/1.1 200"), short(received))
    ensure(b"second-chunk" in received, short(received))
    ensure(first_chunk is not None, "the first chunk was never received")
    ensure(complete >= 0.65, "complete after %.3fs (expected >= 650 ms)" % complete)
    ensure(
        first_chunk < 0.4,
        "first chunk after %.3fs (limit 400 ms), complete after %.3fs" % (first_chunk, complete),
    )


@test
def caches_only_explicit_public_anonymous_responses(context):
    server = ServerProcess(context, {"PAM_TEST_RESPONSE_CACHE": "1"})
    first = response_json(server.http_request(_get("/cached")))
    second = response_json(server.http_request(_get("/cached")))
    authenticated = response_json(server.http_request(_get("/cached", "Authorization: Bearer test\r\n")))
    eq(first.get("calls"), 1, "first calls")
    eq(second.get("calls"), 1, "the public response should be cached")
    eq(authenticated.get("calls"), 2, "authenticated requests must bypass cache")

    metrics = text(server.http_request(METRICS))
    for needle in (
        "pam_http_response_cache_hits_total 1",
        "pam_http_response_cache_misses_total 1",
        "# TYPE pam_http_request_duration_seconds histogram",
        'pam_http_request_duration_seconds_bucket{le="+Inf"}',
    ):
        ensure(needle in metrics, "%r missing from /metrics: %s" % (needle, short(metrics, 3000)))


@test
def continues_w3c_traces_with_a_distinct_server_span(context):
    server = ServerProcess(context)
    inbound = "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-03"
    response = text(server.http_request(_get("/", "traceparent: %s\r\n" % inbound)))
    outbound = None
    for line in response.split("\n"):
        line = line.rstrip("\r")
        if line.startswith("traceparent: "):
            outbound = line[len("traceparent: "):]
            break
    ensure(outbound is not None, "telemetry-enabled server should return traceparent: %s" % short(response))
    ensure(outbound != inbound, "the server must create a child span (got the inbound traceparent back)")
    ensure(outbound.startswith("00-4bf92f3577b34da6a3ce929d0e0e4736-"), outbound)
    ensure(outbound.endswith("-03"), outbound)
    eq(len(outbound), 55, "traceparent length (%s)" % outbound)


def _telemetry_of(response):
    """(x-request-id, traceparent) of a response, None for a missing one."""
    request_id = traceparent = None
    for line in text(response).split("\r\n\r\n", 1)[0].split("\r\n"):
        name, _, value = line.partition(": ")
        if name.lower() == "x-request-id":
            request_id = value
        elif name.lower() == "traceparent":
            traceparent = value
    return request_id, traceparent


@test
def generates_random_trace_ids_in_every_worker(context):
    # A new trace-id and every server span id come from getrandom(), not
    # from the clock, the worker pid and a counter (ratio samplers read the
    # trace-id's low 56 bits; same-pid replicas collided). Flags 03 = sampled
    # + random (W3C Trace Context level 2).
    server = ServerProcess(context, {"PAM_WORKERS": "2"})
    shape = re.compile(r"^00-[0-9a-f]{32}-[0-9a-f]{16}-03$")
    traces, spans, pids = set(), set(), set()
    count = 400
    previous = None
    for i in range(count):
        request_id, traceparent = _telemetry_of(server.http_request(_get("/ping")))
        ensure(traceparent is not None and shape.match(traceparent), "request %d: traceparent %r" % (i, traceparent))
        ensure(request_id is not None and re.match(r"^.+-\d+-\d+$", request_id), "request %d: x-request-id %r" % (i, request_id))
        pids.add(request_id.rsplit("-", 2)[1])
        traces.add(traceparent[3:35])
        spans.add(traceparent[36:52])
        if previous is not None:
            ensure(traceparent[3:11] != previous[3:11], "a predictable prefix: %s after %s" % (traceparent, previous))
        previous = traceparent
    eq(len(pids), 2, "both workers answered (pids %s)" % sorted(pids))
    eq(len(traces), count, "distinct trace-ids")
    eq(len(spans), count, "distinct span ids")

    # an invalid inbound traceparent starts a new trace instead of being continued
    for inbound in ("00-00000000000000000000000000000000-00f067aa0ba902b7-01",
                    "00-4bf92f3577b34da6a3ce929d0e0e4736-0000000000000000-01",
                    "ff-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01"):
        _, traceparent = _telemetry_of(server.http_request(_get("/ping", "traceparent: %s\r\n" % inbound)))
        ensure(traceparent is not None and shape.match(traceparent), "%s: %r" % (inbound, traceparent))
        ensure(traceparent[3:35] not in (inbound[3:35], "4bf92f3577b34da6a3ce929d0e0e4736"), "%s continued: %s" % (inbound, traceparent))

class _Collector:
    """A local OTLP/HTTP JSON trace receiver: the server spans it was sent."""

    def __init__(self, context):
        import http.server

        spans = self.spans = []
        lock = self.lock = threading.Lock()

        class Handler(http.server.BaseHTTPRequestHandler):
            def do_POST(self):
                body = self.rfile.read(int(self.headers.get("content-length") or 0))
                with lock:
                    for resource in json.loads(body).get("resourceSpans", []):
                        for scope in resource.get("scopeSpans", []):
                            spans.extend(scope.get("spans", []))
                self.send_response(200)
                self.send_header("content-type", "application/json")
                self.send_header("content-length", "2")
                self.end_headers()
                self.wfile.write(b"{}")

            def log_message(self, *arguments):
                pass

        self.server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        context.defer(self.server.shutdown)
        self.endpoint = "http://127.0.0.1:%d/v1/traces" % self.server.server_address[1]

    def environment(self, sampler, argument=None):
        environment = {"OTEL_EXPORTER_OTLP_TRACES_ENDPOINT": self.endpoint,
                       "OTEL_EXPORTER_OTLP_TRACES_PROTOCOL": "http/json", "OTEL_BSP_SCHEDULE_DELAY": "50"}
        if sampler is not None:
            environment["OTEL_TRACES_SAMPLER"] = sampler
        if argument is not None:
            environment["OTEL_TRACES_SAMPLER_ARG"] = argument
        return environment

    def received(self, expected):
        """The spans received once `expected` arrived (or after 5 s), plus 300 ms for extras."""
        deadline = time.monotonic() + 5
        while time.monotonic() < deadline:
            with self.lock:
                if len(self.spans) >= expected:
                    break
            time.sleep(0.02)
        time.sleep(0.3)
        with self.lock:
            taken = list(self.spans)
            self.spans.clear()
        return taken


def _sampled_traceparents(server, count, extra=""):
    """The traceparents of `count` requests to /ping, and those with the sampled flag."""
    shape = re.compile(r"^00-[0-9a-f]{32}-[0-9a-f]{16}-0[0-3]$")
    every, sampled = [], []
    for i in range(count):
        _, traceparent = _telemetry_of(server.http_request(_get("/ping", extra)))
        ensure(traceparent is not None and shape.match(traceparent), "request %d: traceparent %r" % (i, traceparent))
        every.append(traceparent)
        if int(traceparent[53:], 16) & 1:
            sampled.append(traceparent)
    return every, sampled


@test
def samples_traces_with_the_opentelemetry_sampler_variables(context):
    # OTEL_TRACES_SAMPLER / OTEL_TRACES_SAMPLER_ARG decide the sampled
    # flag of the traceparent PHP gets and whether the server span is
    # exported; before, every span was exported with flags 03.
    collector = _Collector(context)

    # parentbased_traceidratio 0.1: about 100 of 1000 new traces
    server = ServerProcess(context, collector.environment("parentbased_traceidratio", "0.1"))
    every, sampled = _sampled_traceparents(server, 1000)
    ensure(70 <= len(sampled) <= 130, "%d of 1000 sampled (expected 100 +- 30)" % len(sampled))
    ensure(all(tp.endswith("-02") for tp in every if tp not in sampled), "unsampled new traces carry 02")
    spans = collector.received(len(sampled))
    eq(sorted((span["traceId"], span["spanId"]) for span in spans),
       sorted((tp[3:35], tp[36:52]) for tp in sampled), "the exported spans are the sampled requests")
    ensure(all(span["flags"] == 3 for span in spans), "exported flags: %s" % sorted({span["flags"] for span in spans}))
    # what PHP sees is the same traceparent
    for _ in range(20):
        response = server.http_request(_get("/server-headers"))
        _, header = _telemetry_of(response)
        eq(response_json(response).get("traceparent"), header, "PHP's PAM_TRACEPARENT")
    collector.received(0)
    # parent-based: the client's flag decides, whatever the trace-id
    for flags, exported in (("01", True), ("00", False)):
        inbound = "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-" + flags
        every, sampled = _sampled_traceparents(server, 20, "traceparent: %s\r\n" % inbound)
        ensure(all(tp.startswith(inbound[:36]) and tp.endswith("-" + flags) for tp in every), "%s: %s" % (flags, every[:3]))
        spans = collector.received(20 if exported else 1)
        eq(len(spans), 20 if exported else 0, "spans exported for inbound flags %s" % flags)
        ensure(all(span.get("parentSpanId") == "00f067aa0ba902b7" for span in spans), "parent of the continued spans")

    # always_off: nothing exported, the client's flag is not followed
    server = ServerProcess(context, collector.environment("always_off"))
    every, sampled = _sampled_traceparents(server, 50)
    eq(sampled, [], "always_off sampled")
    every, sampled = _sampled_traceparents(server, 10, "traceparent: 00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01\r\n")
    eq(sampled, [], "always_off with a sampled parent")
    eq(collector.received(1), [], "always_off spans")

    # an invalid sampler is reported once and falls back to parentbased_always_on
    server = ServerProcess(context, dict(collector.environment("jaeger_remote"), PAM_WORKERS="2"))
    every, sampled = _sampled_traceparents(server, 30)
    eq(len(sampled), 30, "parentbased_always_on samples new traces")
    eq(len(collector.received(30)), 30, "spans exported with the fallback")
    every, sampled = _sampled_traceparents(server, 5, "traceparent: 00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-00\r\n")
    eq(sampled, [], "the fallback follows an unsampled parent")
    eq(server.proc.log_tail(20000).count('"event":"otel_traces_sampler_invalid"'), 1, "warnings: %s" % server.proc.log_tail())


@test
def serves_stale_cache_entries_while_one_request_revalidates(context):
    server = ServerProcess(context, {"PAM_TEST_RESPONSE_CACHE": "1"})
    request = _get("/cached-slow")
    warm = response_json(server.http_request(request))
    eq(warm.get("calls"), 1, "warm calls")
    time.sleep(0.15)

    # Expired but inside the stale window: answered at once from the cache
    # while one background request revalidates (the slow PHP call).
    started = time.monotonic()
    stale = response_json(server.http_request(request))
    elapsed = time.monotonic() - started
    eq(stale.get("calls"), 1, "stale response should not wait for PHP")
    ensure(elapsed < 0.09, "the stale answer took %.1f ms (limit 90 ms)" % (elapsed * 1000))
    concurrent = response_json(server.http_request(request))
    eq(concurrent.get("calls"), 1, "one revalidation at a time")

    deadline = time.monotonic() + 3
    while True:
        refreshed = response_json(server.http_request(request))
        if refreshed.get("calls") == 2:
            break
        ensure(time.monotonic() < deadline, "the revalidation never landed (calls=%r)" % refreshed.get("calls"))
        time.sleep(0.02)

    metrics = text(server.http_request(METRICS))
    ensure(
        "pam_http_response_cache_revalidations_total 1" in metrics,
        "pam_http_response_cache_revalidations_total 1 missing: %s" % short(metrics, 3000),
    )


@test
def partitions_cache_entries_by_configured_vary_headers(context):
    server = ServerProcess(context, {"PAM_TEST_RESPONSE_CACHE": "1"})
    english = response_json(server.http_request(_get("/cached", "Accept-Language: en\r\n")))
    portuguese = response_json(server.http_request(_get("/cached", "Accept-Language: pt-BR\r\n")))
    english_again = response_json(server.http_request(_get("/cached", "Accept-Language: en\r\n")))
    eq(english.get("calls"), 1, "en")
    eq(portuguese.get("calls"), 2, "pt-BR")
    eq(english_again.get("calls"), 1, "en again")


@test
def purges_tagged_cache_entries_only_with_valid_credentials(context):
    server = ServerProcess(context, {"PAM_TEST_RESPONSE_CACHE": "1"})
    first_raw = server.http_request(_get("/cached"))
    ensure(b"x-pam-cache-tags" not in first_raw.lower(), "internal cache tags must not leak: %s" % short(first_raw))
    eq(response_json(first_raw).get("calls"), 1, "first calls")
    eq(response_json(server.http_request(_get("/cached"))).get("calls"), 1, "second calls")

    unauthorized = server.http_request(
        "POST /__pam/cache/purge HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: application/json\r\n"
        'Content-Length: 17\r\nConnection: close\r\n\r\n{"tag":"catalog"}'
    )
    ensure(unauthorized.startswith(b"HTTP/1.1 401"), "unauthorized purge: %s" % short(unauthorized))

    authorized = server.http_request(
        "POST /__pam/cache/purge HTTP/1.1\r\nHost: 127.0.0.1\r\n"
        "Authorization: Bearer pam-test-cache-purge-secret-32-bytes\r\nContent-Type: application/json\r\n"
        'Content-Length: 17\r\nConnection: close\r\n\r\n{"tag":"catalog"}'
    )
    ensure(authorized.startswith(b"HTTP/1.1 200"), "authorized purge: %s" % short(authorized))
    eq(response_json(authorized).get("purged"), 1, "purged")
    eq(response_json(server.http_request(_get("/cached"))).get("calls"), 2, "calls after the purge")


@test
def interleaves_suspended_php_requests_without_context_leaks(context):
    server = ServerProcess(context)
    started = time.monotonic()

    def client(index):
        body = "request-%d" % index
        response = server.http_request(
            "POST /async-context HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: %d\r\nConnection: close\r\n\r\n%s"
            % (len(body), body)
        )
        ensure(response.startswith(b"HTTP/1.1 200 OK"), short(response))
        ensure(b"x-async-context: isolated" in response.lower(), short(response))
        payload = response_json(response)
        eq(payload.get("bodyBefore"), body, "bodyBefore")
        eq(payload.get("bodyAfter"), body, "bodyAfter")
        eq(payload.get("requestIdBefore"), payload.get("requestIdAfter"), "request id before/after the suspension")
        return payload["requestIdAfter"]

    request_ids = run_threads([(lambda index=index: client(index)) for index in range(20)])
    eq(len(set(request_ids)), 20, "request contexts must remain isolated")
    elapsed = time.monotonic() - started
    ensure(elapsed < 0.7, "20 x 50ms timers were serialized instead of interleaved: %.3fs" % elapsed)

    response = server.http_request(_get("/async-stream"))
    ensure(response.startswith(b"HTTP/1.1 200 OK"), short(response))
    eq(response_json(response).get("payload"), "stream-ready", "/async-stream payload")

    response = server.http_request(_get("/native-io"))
    ensure(response.startswith(b"HTTP/1.1 200 OK"), short(response))
    payload = response_json(response)
    eq(payload.get("contents"), "native-file", "contents")
    eq(payload.get("written"), 11, "written")
    eq(payload.get("process"), "NATIVE-PROCESS", "process")
    eq(payload.get("successful"), True, "successful")
    ensure(isinstance(payload.get("addresses"), list) and payload["addresses"], "addresses: %r" % payload)

    response = server.http_request(_get("/native-process-timeout"))
    ensure(response.startswith(b"HTTP/1.1 200 OK"), short(response))
    payload = response_json(response)
    eq(payload.get("kind"), 2, "kind")
    duration = payload.get("durationMs")
    ensure(
        isinstance(duration, (int, float)) and duration < 500.0,
        "process group cleanup exceeded its deadline: %r" % payload,
    )

    stream = socket.create_connection(("127.0.0.1", server.port), timeout=10)
    try:
        stream.settimeout(0.03)
        stream.sendall(b"GET /stream HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
        first_delivery = _read_until_close_or_timeout(stream)
        first_text = first_delivery.decode("utf-8")
        ensure("first-chunk" in first_text, "first delivery (30 ms read timeout): %s" % short(first_text))
        ensure("second-chunk" not in first_text, "first delivery: %s" % short(first_text))
        stream.settimeout(1)
        remainder = b""
        while True:
            data = stream.recv(65536)
            if not data:
                break
            remainder += data
        ensure(b"second-chunk" in remainder, "remainder: %s" % short(remainder))
    finally:
        stream.close()

    response = text(server.http_request(_get("/sse")))
    ensure("content-type: text/event-stream" in response, response)
    ensure('data: {"event":1}' in response, response)
    ensure('data: {"event":2}' in response, response)

    response = server.http_request(
        "GET /http-client HTTP/1.1\r\nHost: 127.0.0.1:%d\r\nConnection: close\r\n\r\n" % server.port
    )
    ensure(response.startswith(b"HTTP/1.1 200 OK"), short(response))
    payload = response_json(response)
    eq(payload.get("status"), 200, "/http-client status")
    eq((payload.get("upstream") or {}).get("message"), "pong", "upstream.message")
    eq((payload.get("upstream") or {}).get("query"), "client", "upstream.query")

    payload = response_json(server.http_request(_get("/request-scope")))
    eq(payload.get("value"), "lifecycle", "request-scope value")
    ensure(str(payload.get("id", "")).startswith("standalone-"), "request-scope id: %r" % payload)
    payload = response_json(server.http_request(_get("/request-scope-state")))
    eq(payload.get("cleanups"), 1, "cleanups")
    eq((payload.get("metrics") or {}).get("activeScopes"), 1, "metrics.activeScopes")
    eq((payload.get("metrics") or {}).get("cleanupFailures"), 0, "metrics.cleanupFailures")


@test
def serves_cleartext_http2_with_prior_knowledge_and_concurrent_streams(context):
    curl = shutil.which("curl")
    if curl is None:
        raise Skip("curl should be installed for the HTTP/2 integration test")
    server = ServerProcess(context)
    argv = [curl, "--silent", "--show-error", "--http2-prior-knowledge", "--parallel", "--parallel-max", "16",
            "--write-out", "%{http_version} %{response_code}\n"]
    for index in range(32):
        argv += ["--output", "/dev/null", "http://127.0.0.1:%d/ping?query=h2c%d" % (server.port, index)]
    done = subprocess.run(argv, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=60)
    ensure(done.returncode == 0, "curl exited %d: %s" % (done.returncode, text(done.stderr)))
    answers = text(done.stdout).splitlines()
    eq(len(answers), 32, "curl answers (%s)" % text(done.stdout))
    ensure(all(line == "2 200" for line in answers), text(done.stdout))


def _curl_has_http3(curl):
    done = subprocess.run([curl, "--version"], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=10)
    return any(line.startswith("Features:") and "HTTP3" in line.split() for line in text(done.stdout).splitlines())


def _http3_curl(curl):
    """$CURL_H3 (as tests/e2e/http/tls-h3 reads it), else the host curl if it speaks HTTP/3."""
    configured = os.environ.get("CURL_H3", "").strip()
    if configured:
        return configured.split()
    return [curl] if _curl_has_http3(curl) else None


@test
def serves_https_and_negotiates_http2_and_http3(context):
    curl = shutil.which("curl")
    openssl = shutil.which("openssl")
    if curl is None or openssl is None:
        raise Skip("curl and openssl should be installed for the TLS integration test")
    directory = temporary_path("tls-test")
    os.mkdir(directory)
    context.defer(lambda: remove(directory))
    certificate = os.path.join(directory, "certificate.pem")
    key = os.path.join(directory, "key.pem")
    generated = subprocess.run(
        [openssl, "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-keyout", key, "-out", certificate,
         "-subj", "/CN=localhost", "-addext", "subjectAltName=DNS:localhost",
         "-addext", "basicConstraints=critical,CA:FALSE", "-days", "1"],
        stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=60,
    )
    ensure(generated.returncode == 0, "openssl certificate generation failed")
    server = ServerProcess(context, {"PAM_TLS_CERT": certificate, "PAM_TLS_KEY": key})
    done = subprocess.run(
        [curl, "--silent", "--show-error", "--insecure", "--http2", "--dump-header", "-",
         "https://127.0.0.1:%d/ping?query=tls" % server.port, "--write-out", "\n%{http_version}"],
        stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=60,
    )
    ensure(done.returncode == 0, "curl exited %d: %s" % (done.returncode, text(done.stderr)))
    response = text(done.stdout)
    ensure('"query":"tls"' in response, response)
    ensure(response.endswith("\n2"), "not served over HTTP/2: %s" % response)
    if "alt-svc:" not in response.lower():
        # The C core has no HTTP/3 listener yet (owned by another workstream):
        # it advertises no Alt-Svc at all. Every other leg above ran.
        context.gap("no HTTP/3: the TLS listener advertises no Alt-Svc h3 (expected %r)"
                    % ('alt-svc: h3=":%d"; ma=86400' % server.port))
        return
    ensure('alt-svc: h3=":%d"; ma=86400' % server.port in response.lower(), "wrong HTTP/3 Alt-Svc: %s" % response)

    h3curl = _http3_curl(curl)
    if h3curl is None:
        raise Skip(
            "HTTPS/HTTP2/Alt-Svc legs passed; the HTTP/3 request needs a QUIC client "
            "(set CURL_H3: this curl has no HTTP3 feature and python3 stdlib has no QUIC)"
        )
    done = subprocess.run(
        h3curl + ["--silent", "--show-error", "--http3-only", "--cacert", certificate,
         "--resolve", "localhost:%d:127.0.0.1" % server.port, "--write-out", "\n%{response_code}",
         "https://localhost:%d/ping?query=quic" % server.port],
        stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=60,
    )
    ensure(done.returncode == 0, "curl --http3-only exited %d: %s" % (done.returncode, text(done.stderr)))
    body, _, status = text(done.stdout).rpartition("\n")
    eq(status, "200", "HTTP/3 status")
    ensure('"query":"quic"' in body, body)


def _negotiated_group(openssl, port, groups):
    """The key exchange group of a TLS 1.3 handshake whose client offers only `groups`."""
    done = subprocess.run(
        [openssl, "s_client", "-connect", "127.0.0.1:%d" % port, "-servername", "localhost", "-tls1_3",
         "-groups", groups, "-brief"],
        stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=60,
    )
    output = text(done.stdout)
    # "Negotiated TLS1.3 group: X25519MLKEM768", "Peer Temp Key: X25519, 253 bits"
    # or "Peer Temp Key: ECDH, prime256v1, 256 bits", depending on the group
    found = re.search(r"(?m)^(?:Negotiated TLS1\.3 group|Peer Temp Key|Server Temp Key): *(?:ECDH, *)?([A-Za-z0-9-]+)",
                      output)
    ensure(done.returncode == 0 and found, "s_client -groups %s exited %d: %s" % (groups, done.returncode, output[-800:]))
    return found.group(1)


@test
def offers_the_post_quantum_hybrid_key_exchange_first(context):
    openssl = shutil.which("openssl")
    if openssl is None:
        raise Skip("openssl should be installed for the TLS key exchange test")
    version = subprocess.run([openssl, "version"], stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                             stderr=subprocess.DEVNULL, timeout=60)
    if not text(version.stdout).startswith("OpenSSL 3."):
        # LibreSSL (macOS) has other s_client options and output
        raise Skip("the TLS key exchange test reads OpenSSL 3's s_client: %s" % text(version.stdout).strip())
    directory = temporary_path("tls-groups")
    os.mkdir(directory)
    context.defer(lambda: remove(directory))
    certificate = os.path.join(directory, "certificate.pem")
    key = os.path.join(directory, "key.pem")
    generated = subprocess.run(
        [openssl, "req", "-x509", "-newkey", "ec", "-pkeyopt", "ec_paramgen_curve:P-256", "-nodes", "-keyout", key,
         "-out", certificate, "-subj", "/CN=localhost", "-addext", "subjectAltName=DNS:localhost", "-days", "1"],
        stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=60,
    )
    ensure(generated.returncode == 0, "openssl certificate generation failed")
    server = ServerProcess(context, {"PAM_TLS_CERT": certificate, "PAM_TLS_KEY": key})
    # Clients without ML-KEM still get a classic group.
    eq(_negotiated_group(openssl, server.port, "X25519"), "X25519", "a client offering X25519 only")
    p256 = _negotiated_group(openssl, server.port, "P-256")
    ensure(p256 in ("P-256", "prime256v1"), "a client offering P-256 only got %s" % p256)
    kems = subprocess.run([openssl, "list", "-kem-algorithms"], stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                          stderr=subprocess.DEVNULL, timeout=60)
    if "ML-KEM-768" not in text(kems.stdout):
        raise Skip("classic groups passed; the hybrid leg needs an openssl with ML-KEM (3.5 or later)")
    eq(_negotiated_group(openssl, server.port, "X25519MLKEM768:X25519"), "X25519MLKEM768",
       "a client offering the hybrid and X25519")


@test
def serves_rest_and_websocket_events_on_the_same_port(context):
    server = ServerProcess(context)

    slow_client = socket.create_connection(("127.0.0.1", server.port), timeout=5)
    slow_client.settimeout(1)
    slow_client.sendall(b"GET /ping HTTP/1.1\r\nHost:")
    time.sleep(0.2)
    slow_response = text(_read_until_close_or_timeout(slow_client))
    slow_client.close()
    ensure(slow_response == "" or "408 Request Timeout" in slow_response, "slow header: %s" % short(slow_response))

    slow_body = socket.create_connection(("127.0.0.1", server.port), timeout=5)
    slow_body.settimeout(1)
    slow_body.sendall(b"POST /echo HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 100\r\nConnection: close\r\n\r\nx")
    time.sleep(0.2)
    slow_body_response = text(_read_until_close_or_timeout(slow_body))
    slow_body.close()
    ensure("408 Request Timeout" in slow_body_response, "slow body: %s" % short(slow_body_response))

    oversized = "x" * 1025
    response = server.http_request(
        "POST /echo HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: %d\r\nConnection: close\r\n\r\n%s"
        % (len(oversized), oversized)
    )
    ensure(response.startswith(b"HTTP/1.1 413 Payload Too Large"), short(response))

    many_headers = "".join("X-Test-%d: value\r\n" % index for index in range(17))
    response = server.http_request(_get("/ping", many_headers))
    ensure(response.startswith(b"HTTP/1.1 431 Request Header Fields Too Large"), short(response))

    response = text(server.http_request(_get("/ping?query=memory")))
    ensure(response.startswith("HTTP/1.1 200 OK"), short(response))
    ensure('{"message":"pong","query":"memory"}' in response, response)

    body = '{"value":"request-body"}'
    response = text(server.http_request(
        "POST /echo HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: application/json\r\nX-Pam-Test: header-value\r\n"
        "Content-Length: %d\r\nConnection: close\r\n\r\n%s" % (len(body), body)
    ))
    ensure(response.startswith("HTTP/1.1 200 OK"), short(response))
    ensure("request-body" in response, response)
    ensure("header-value" in response, response)

    body = "name=David&role=developer"
    response = text(server.http_request(
        "POST /context HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: application/x-www-form-urlencoded\r\n"
        "Cookie: client=browser\r\nContent-Length: %d\r\nConnection: close\r\n\r\n%s" % (len(body), body)
    ))
    ensure(response.startswith("HTTP/1.1 202 Accepted"), short(response))
    for needle in ("x-native-header: captured", "set-cookie: pam=compatible", '"cookie":"browser"', '"name":"David"',
                   '"raw":"name=David&role=developer"', '"requestId":"standalone-'):
        ensure(needle in response, "%r missing: %s" % (needle, response))

    response = text(server.http_request(
        "OPTIONS /ping HTTP/1.1\r\nHost: 127.0.0.1\r\nOrigin: https://app.example\r\n"
        "Access-Control-Request-Method: GET\r\nConnection: close\r\n\r\n"
    ))
    ensure(response.startswith("HTTP/1.1 204 No Content"), short(response))
    ensure("access-control-allow-origin: https://app.example" in response, response)

    response = text(server.http_request(METRICS))
    ensure(response.startswith("HTTP/1.1 200 OK"), short(response))
    for needle in ("pam_http_requests_total", "pam_event_loop_lag_seconds", "pam_event_loop_lag_max_seconds",
                   "pam_event_loop_lag_average_seconds", "pam_process_resident_memory_bytes", "pam_php_fibers"):
        ensure(needle in response, "%r missing from /metrics: %s" % (needle, short(response, 3000)))

    boundary = "pam-boundary"
    body = (
        "--{b}\r\nContent-Disposition: form-data; name=\"description\"\r\n\r\ncontract\r\n--{b}\r\n"
        "Content-Disposition: form-data; name=\"document\"; filename=\"proof.txt\"\r\nContent-Type: text/plain\r\n\r\n"
        "uploaded-content\r\n--{b}--\r\n"
    ).format(b=boundary)
    response = text(server.http_request(
        "POST /upload HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: multipart/form-data; boundary=%s\r\n"
        "Content-Length: %d\r\nConnection: close\r\n\r\n%s" % (boundary, len(body), body)
    ))
    for needle in ('"field":"contract"', '"filename":"proof.txt"', '"contents":"uploaded-content"'):
        ensure(needle in response, "%r missing: %s" % (needle, response))

    # PHP semantics for array field names, as sent by `<input name="x[]">`,
    # Livewire uploads (`files[]`) and nested Laravel form requests.
    def part(name, filename, value):
        if filename is not None:
            return (
                "--%s\r\nContent-Disposition: form-data; name=\"%s\"; filename=\"%s\"\r\n"
                "Content-Type: text/plain\r\n\r\n%s\r\n" % (boundary, name, filename, value)
            )
        return "--%s\r\nContent-Disposition: form-data; name=\"%s\"\r\n\r\n%s\r\n" % (boundary, name, value)

    body = "".join([
        part("tags[]", None, "a"),
        part("tags[]", None, "b"),
        part("meta[owner][id]", None, "7"),
        part("photos[]", "one.txt", "first\r\n--almost-a-boundary"),
        part("photos[]", "two.txt", "second"),
        part("profile[avatar]", "me.png", "png"),
        "--%s--\r\n" % boundary,
    ])
    response = text(server.http_request(
        "POST /upload-nested HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: multipart/form-data; boundary=%s\r\n"
        "Content-Length: %d\r\nConnection: close\r\n\r\n%s" % (boundary, len(body), body)
    ))
    for needle in ('"post":{"tags":["a","b"],"meta":{"owner":{"id":"7"}}}', '"names":["one.txt","two.txt"]',
                   '"sizes":[26,6]', '"contents":["first\\r\\n--almost-a-boundary","second"]', '"avatar":"me.png"'):
        ensure(needle in response, "%r missing: %s" % (needle, response))

    # Uploads are streamed to temporary files like PHP's SAPIs do: far larger
    # than maxBodyBytes (1 KiB here), registered for is_uploaded_file() and
    # move_uploaded_file(), and deleted when the request ends.
    payload = bytes(index % 251 for index in range(1_500_000))
    digest = hashlib.sha256(payload).hexdigest()
    for moved in (False, True):
        body = (
            "--{b}\r\nContent-Disposition: form-data; name=\"move\"\r\n\r\n{m}\r\n--{b}\r\n"
            "Content-Disposition: form-data; name=\"document\"; filename=\"big.bin\"\r\n"
            "Content-Type: application/octet-stream\r\n\r\n"
        ).format(b=boundary, m=int(moved)).encode() + payload + ("\r\n--%s--\r\n" % boundary).encode()
        request = (
            "POST /upload-stream HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: multipart/form-data; boundary=%s\r\n"
            "Content-Length: %d\r\nConnection: close\r\n\r\n" % (boundary, len(body))
        ).encode() + body
        response = text(server.http_request(request))
        ensure(response.startswith("HTTP/1.1 200"), short(response))
        result = json.loads(response.split("\r\n\r\n")[1])
        eq(result.get("size"), 1_500_000, "size (%s)" % response)
        eq(result.get("error"), 0, "error (%s)" % response)
        eq(result.get("uploaded"), True, "uploaded (%s)" % response)
        eq(result.get("input"), 0, "php://input is empty for multipart (%s)" % response)
        eq(result.get("sha256"), digest, "sha256")
        eq(result.get("moved"), moved, "moved (%s)" % response)
        if moved:
            eq(result.get("uploadedAfterMove"), False, "uploadedAfterMove (%s)" % response)
        temporary = result["tmp"]
        poll_until(lambda: not os.path.exists(temporary), 2, 0.01)
        ensure(not os.path.exists(temporary), "%s was not deleted" % temporary)

    response = text(server.http_request(_get("/session")))
    ensure('"visits":1' in response, response)
    cookie = None
    for line in response.split("\r\n"):
        if line.lower().startswith("set-cookie: pamsessid="):
            cookie = line.split(":", 1)[1].strip().split(";")[0]
            break
    ensure(cookie is not None, "session response should set a cookie: %s" % response)
    response = text(server.http_request(_get("/session", "Cookie: %s\r\n" % cookie)))
    ensure('"visits":2' in response, response)
    response = text(server.http_request(_get("/session")))
    ensure('"visits":1' in response, response)

    compression_client = socket.create_connection(("127.0.0.1", server.port), timeout=5)
    compression_client.settimeout(1)
    try:
        compression_client.sendall(
            b"GET /ws HTTP/1.1\r\nHost: 127.0.0.1\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            b"Sec-WebSocket-Version: 13\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
            b"Sec-WebSocket-Extensions: permessage-deflate; client_max_window_bits\r\n\r\n"
        )
        compression_response = b""
        while b"\r\n\r\n" not in compression_response:
            data = compression_client.recv(1024)
            ensure(len(data) > 0, "the compression upgrade closed: %r" % compression_response)
            compression_response += data
    finally:
        compression_client.close()
    compression_text = text(compression_response)
    ensure(compression_text.startswith("HTTP/1.1 101"), compression_text)
    ensure("sec-websocket-extensions: permessage-deflate" in compression_text.lower(), compression_text)
    time.sleep(0.03)

    first_socket, first_welcome = _connect_websocket(server.port)
    context.defer(first_socket.drop)
    eq(first_welcome.get("event"), "welcome", "first welcome")
    first_socket_id = first_welcome["data"]["socketId"]
    ensure(first_socket_id.startswith("socket-"), first_socket_id)

    second_socket, second_welcome = _connect_websocket(server.port)
    context.defer(second_socket.drop)
    eq(second_welcome.get("event"), "welcome", "second welcome")
    second_socket_id = second_welcome["data"]["socketId"]
    ensure(first_socket_id != second_socket_id, "socket ids collide: %s" % first_socket_id)

    eq(_upgrade_status(server.port), 503, "a third socket past websocketMaxConnections=2")

    first_socket.send_text('{"event":"echo","data":{"value":"realtime"}}')
    for echo in (first_socket.read_event(), second_socket.read_event()):
        eq(echo.get("event"), "echo", "echo event")
        eq(echo["data"].get("value"), "realtime", "echo value")
        eq(echo["data"].get("socketId"), first_socket_id, "echo socketId")

    second_socket.send_text('{"event":"room_echo","data":{"value":"room-value"}}')
    for room_echo in (first_socket.read_event(), second_socket.read_event()):
        eq(room_echo.get("event"), "room_echo", "room_echo event")
        eq(room_echo["data"].get("value"), "room-value", "room_echo value")

    first_socket.send_text('{"id":"ack-1","event":"echo","data":{"value":"with-ack"}}')
    first_socket.read_event()
    acknowledgement = first_socket.read_event()
    second_socket.read_event()
    eq(acknowledgement.get("ack"), "ack-1", "ack")
    eq((acknowledgement.get("data") or {}).get("accepted"), True, "ack data.accepted")

    second_socket.send_binary(b"binary")
    kind, value = second_socket.read()
    eq((kind, value), ("binary", b"BINARY"), "binary echo")

    first_socket.close()
    second_socket.close()
    time.sleep(0.03)

    resumable, resumable_welcome = _connect_websocket(server.port)
    stable_session = resumable_welcome["data"]["socketId"]
    resume_token = resumable_welcome["data"]["resumeToken"]
    resumable.close()
    resumable.drop()
    time.sleep(0.03)

    eq(
        _upgrade_status(server.port, "/ws?sessionId=%s&resumeToken=invalid" % stable_session),
        401,
        "resume with an invalid token",
    )

    reconnected = WebSocket(server.port, "/ws?sessionId=%s&resumeToken=%s" % (stable_session, resume_token))
    context.defer(reconnected.drop)
    welcome = reconnected.read_event()
    eq(welcome["data"].get("socketId"), stable_session, "resumed socketId")
    reconnected.send_text("x" * 2048)
    outcome = _closed_or_error(reconnected)
    ensure(outcome is True, "an over-limit message must close the socket: %s" % outcome)
    reconnected.drop()
    time.sleep(0.03)

    denied_socket = WebSocket(server.port, headers=[("x-deny", "yes")])
    context.defer(denied_socket.drop)
    outcome = _closed_or_error(denied_socket)
    ensure(outcome is True, "a socket denied by auth must be closed: %s" % outcome)

    rate_limited = ServerProcess(context, {"PAM_TEST_RATE_LIMIT": "1"})
    barrier = threading.Barrier(8)

    def limited():
        barrier.wait()
        return rate_limited.http_request(PING)

    responses = run_threads([limited] * 8)
    ensure(
        any(response.startswith(b"HTTP/1.1 429 Too Many Requests") for response in responses),
        "rate limiter did not reject a request: %s" % [first_line(response) for response in responses],
    )


# The fixture closes a keep-alive connection idle for headerReadTimeoutMs
# (100 ms): a held connection needs longer on a loaded runner.
HOLD_IDLE = {"PAM_TEST_HEADER_READ_TIMEOUT": "10000"}


def _held_connection(port):
    """A keep-alive connection the worker holds, idle after one request."""
    held = http.client.HTTPConnection("127.0.0.1", port, timeout=8)
    held.connect()
    held.auto_open = 0  # a later request goes on this connection, or fails
    held.request("GET", "/ping")
    answer = held.getresponse()
    eq(answer.status, 200, "GET /ping on the held connection: %s" % text(answer.read()))
    answer.read()
    return held


def _held_request(held, path):
    """(status line and body, Retry-After) of a request on a held connection."""
    try:
        held.request("GET", path)
        answer = held.getresponse()
        return "HTTP/1.1 %d %s" % (answer.status, text(answer.read())), answer.getheader("retry-after")
    except (OSError, http.client.HTTPException) as error:
        return "transport error: %r" % error, None


def _exit_status(proc, timeout):
    try:
        return proc.popen.wait(timeout)
    except subprocess.TimeoutExpired:
        return None


@test
def a_websocket_event_that_exits_leaves_no_engine_for_later_work(context):
    # A WebSocket handler that leaves through exit() leaves the engine as an
    # HTTP one does, and the worker did not even drain: the next events and
    # every later request, from any client, ran on that engine. No more PHP runs: the event after it is not
    # dispatched, a request the worker holds gets 503 with Retry-After, and
    # the worker drains and exits for its replacement.
    server = ServerProcess(context, HOLD_IDLE)
    held = _held_connection(server.port)
    websocket, welcome = _connect_websocket(server.port)
    context.defer(websocket.drop)
    eq(welcome["event"], "welcome", "first WebSocket event")
    websocket.send_text('{"event":"exit_now","data":{}}')
    websocket.send_text('{"id":"after-exit","event":"echo","data":{"value":"after-exit"}}')
    outcome = _closed_or_error(websocket)
    ensure(outcome is True, "the WebSocket event after the exit ran PHP: %s\n%s" % (outcome, server.proc.log_tail()))
    websocket.drop()
    answer, retry_after = _held_request(held, "/in-flight")
    held.close()
    ensure("exit-in-websocket" not in answer,
           "the held request ran on the engine the exit left: %s\n%s" % (short(answer), server.proc.log_tail()))
    ensure(answer.startswith("HTTP/1.1 503") and retry_after == "1",
           "the held request after the exit: %s (retry-after %r)" % (short(answer), retry_after))
    eq(_exit_status(server.proc, 15), 70, "exit status of the worker the exit left (EX_SOFTWARE, recycled)")


@test
def a_cancelled_request_that_exits_leaves_no_engine_for_the_requests_the_worker_holds(context):
    # The client of a waiting request leaves, and the request's cleanup (a
    # finally, a catch of the cancellation, a destructor) leaves through
    # exit(): the engine is as unusable as after any other bailout, and a
    # request the worker holds must not run PHP on it.
    marker = temporary_path("cancel-exit")
    context.defer(lambda: [remove(marker + suffix) for suffix in (".parked", ".cancelled")])
    server = ServerProcess(context, dict(HOLD_IDLE, PAM_TEST_CANCEL_MARKER=marker))
    held = _held_connection(server.port)
    client = socket.create_connection(("127.0.0.1", server.port), timeout=5)
    client.sendall(b"GET /exit-on-cancel HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
    ensure(poll_until(lambda: os.path.exists(marker + ".parked"), 5), "the request never started waiting")
    client.shutdown(socket.SHUT_RDWR)
    client.close()
    # Written by the cleanup right before its exit(), inside the worker's
    # cancellation call: the held request is read only after that call.
    ensure(poll_until(lambda: os.path.exists(marker + ".cancelled"), 5), "the request was never cancelled")
    answer, retry_after = _held_request(held, "/in-flight")
    held.close()
    ensure("exit-on-cancel" not in answer,
           "the held request ran on the engine the cancellation's exit left: %s\n%s"
           % (short(answer), server.proc.log_tail()))
    ensure(answer.startswith("HTTP/1.1 503") and retry_after == "1",
           "the held request after the cancellation's exit: %s (retry-after %r)" % (short(answer), retry_after))
    eq(_exit_status(server.proc, 15), 70, "exit status of the worker the exit left (EX_SOFTWARE, recycled)")


@test
def cancels_suspended_php_when_the_http_client_disconnects(context):
    server = ServerProcess(context)
    client = socket.create_connection(("127.0.0.1", server.port), timeout=5)
    client.sendall(b"GET /disconnect-cancel HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
    time.sleep(0.05)
    client.shutdown(socket.SHUT_RDWR)
    client.close()

    deadline = time.monotonic() + 2
    while True:
        metrics = text(server.http_request(METRICS))
        value = None
        for line in metrics.splitlines():
            if line.startswith("pam_http_client_disconnect_cancellations_total "):
                try:
                    value = int(line.split(" ", 1)[1])
                except ValueError:
                    value = None
                break
        if value is not None and value >= 1:
            break
        ensure(time.monotonic() < deadline, "disconnect cancellation was not observed:\n%s" % short(metrics, 3000))
        time.sleep(0.02)
    eq(value, 1, "pam_http_client_disconnect_cancellations_total")

    recovered = server.http_request(PING)
    ensure(recovered.startswith(b"HTTP/1.1 200 OK"), short(recovered))


@test
def resolves_the_client_from_the_right_of_x_forwarded_for(context):
    def client_ip(server, forwarded):
        response = server.http_request(_get("/client-ip", "X-Forwarded-For: %s\r\n" % forwarded))
        ensure(response.startswith(b"HTTP/1.1 200 OK"), short(response))
        return response_json(response).get("remoteAddress")

    # The peer (127.0.0.1) is a trusted proxy: the client is the address it
    # appended, not the forged one on the left; junk is never the address.
    server = ServerProcess(context, {"PAM_TEST_TRUSTED_PROXIES": "127.0.0.1"})
    eq(client_ip(server, "6.6.6.6, 203.0.113.9"), "203.0.113.9", "trusted 127.0.0.1")
    eq(client_ip(server, "<script>alert(1)</script>"), "127.0.0.1", "junk X-Forwarded-For")
    server.proc.cleanup()

    # Ranges come from the option or from PAM_TRUSTED_PROXIES.
    server = ServerProcess(context, {"PAM_TRUSTED_PROXIES": "127.0.0.0/8, 10.0.0.0/8"})
    eq(client_ip(server, "6.6.6.6, 198.51.100.4, 10.1.2.3"), "198.51.100.4", "PAM_TRUSTED_PROXIES ranges")
    server.proc.cleanup()

    # Without trusted proxies the header is ignored.
    server = ServerProcess(context)
    eq(client_ip(server, "6.6.6.6"), "127.0.0.1", "no trusted proxies")


@test
def metrics_need_the_configured_token(context):
    server = ServerProcess(context, {"PAM_METRICS_TOKEN": "metrics-token-for-tests"})
    anonymous = server.http_request(METRICS)
    ensure(b"pam_http_requests_total" not in anonymous, "anonymous /metrics: %s" % short(anonymous))
    wrong = server.http_request(_get("/metrics", "Authorization: Bearer nope\r\n"))
    ensure(b"pam_http_requests_total" not in wrong, "wrong token /metrics: %s" % short(wrong))
    allowed = server.http_request(_get("/metrics", "Authorization: Bearer metrics-token-for-tests\r\n"))
    ensure(allowed.startswith(b"HTTP/1.1 200 OK"), short(allowed))
    ensure(b"pam_http_requests_total" in allowed, short(allowed))


@test
def rejects_cross_origin_websocket_upgrades(context):
    server = ServerProcess(context)
    # A page on another site cannot open a socket with the user's cookies.
    eq(_upgrade_status(server.port, headers=[("origin", "https://evil.example")]), 403, "evil origin")
    # Listed origins (corsOrigins here), the same host and non-browser
    # clients (no Origin) are accepted.
    eq(_upgrade_status(server.port, headers=[("origin", "https://app.example")]), 101, "listed origin")
    eq(
        _upgrade_status(server.port, headers=[("origin", "http://127.0.0.1:%d" % server.port)]),
        101,
        "same-host origin",
    )
    eq(_upgrade_status(server.port), 101, "no Origin")


# ---- server-made error responses, byte for byte (Rust 2.2.27 reference) ----

def _wire(port, data, wait=2.0, then=None):
    """Raw exchange: the bytes the server sent, then <EOF>, <TIMEOUT> or <RESET>."""
    stream = socket.create_connection(("127.0.0.1", port), timeout=5)
    stream.settimeout(wait)
    chunks = []
    try:
        stream.sendall(data)
        while True:
            chunk = stream.recv(65536)
            if not chunk:
                chunks.append(b"<EOF>")
                break
            chunks.append(chunk)
    except socket.timeout:
        chunks.append(b"<TIMEOUT>")
    except OSError:
        chunks.append(b"<RESET>")
    finally:
        stream.close()
    return _normalize_wire(b"".join(chunks))


def _normalize_wire(data):
    """Masks what changes between runs: Date, traceparent, the duration in
    Server-Timing and the pid/sequence of generated request ids."""
    out = data.decode("latin-1")
    out = re.sub(r"(?im)^date: [^\r\n]*", "date: <DATE>", out)
    out = re.sub(r"(?im)^traceparent: 00-[0-9a-f]{32}-[0-9a-f]{16}-03", "traceparent: <TP>", out)
    out = re.sub(r"(?im)^server-timing: pam;dur=[0-9.]+", "server-timing: pam;dur=<N>", out)
    out = re.sub(r"(?im)^x-request-id: standalone-\d+-\d+", "x-request-id: standalone-<N>", out)
    return out


_H = "Host: 127.0.0.1\r\n"
_TELEMETRY = "x-request-id: standalone-<N>\r\ntraceparent: <TP>\r\nserver-timing: pam;dur=<N>\r\n"


def _protocol_error(status_line):
    """hyper's automatic answer to a head it cannot parse."""
    return "HTTP/1.1 %s\r\nconnection: close\r\ncontent-length: 0\r\ndate: <DATE>\r\n\r\n<EOF>" % status_line


def _json_error(status_line, reason, message, connection="", extra="", telemetry=_TELEMETRY, body=True, end="<EOF>"):
    payload = '{"error":"%s","message":"%s"}' % (reason, message)
    return "HTTP/1.1 %s\r\ncontent-type: application/json; charset=utf-8\r\n%s%scontent-length: %d\r\n%sdate: <DATE>\r\n\r\n%s%s" % (
        status_line, extra, telemetry, len(payload), connection, payload if body else "", end)


_TOO_LARGE = ("413 Payload Too Large", "Payload Too Large", "request body exceeds the configured limit")
_TIMEOUT = ("408 Request Timeout", "Request Timeout", "request body was not received before its timeout")
_HEADERS = ("431 Request Header Fields Too Large", "Request Header Fields Too Large",
            "request headers exceed the configured limit")


@test
def answers_unparsable_heads_like_hyper(context):
    server = ServerProcess(context)
    cases = [
        ("request line", b"GARBAGE\r\n\r\n", "400 Bad Request"),
        ("HTTP version", ("GET /ping HTTP/2.0\r\n" + _H + "\r\n").encode(), "400 Bad Request"),
        ("method", ("G(T /ping HTTP/1.1\r\n" + _H + "\r\n").encode(), "400 Bad Request"),
        ("space before colon", ("GET /ping HTTP/1.1\r\n" + _H + "X-A : b\r\n\r\n").encode(), "400 Bad Request"),
        ("invalid Content-Length", ("POST /echo HTTP/1.1\r\n" + _H + "Content-Length: +5\r\n\r\nhello").encode(),
         "400 Bad Request"),
        ("conflicting Content-Length", ("POST /echo HTTP/1.1\r\n" + _H + "Content-Length: 1\r\nContent-Length: 2\r\n\r\nxy").encode(),
         "400 Bad Request"),
        ("non-chunked Transfer-Encoding", ("POST /echo HTTP/1.1\r\n" + _H + "Transfer-Encoding: gzip\r\n\r\n").encode(),
         "400 Bad Request"),
        ("chunked not last", ("POST /echo HTTP/1.1\r\n" + _H + "Transfer-Encoding: chunked\r\nTransfer-Encoding: identity\r\n\r\n").encode(),
         "400 Bad Request"),
        ("Transfer-Encoding on HTTP/1.0", ("POST /echo HTTP/1.0\r\n" + _H + "Transfer-Encoding: chunked\r\n\r\n0\r\n\r\n").encode(),
         "400 Bad Request"),
        ("NUL in a value", ("GET /ping HTTP/1.1\r\n" + _H + "X-A: a\x00b\r\n\r\n").encode("latin-1"), "400 Bad Request"),
        ("URI over 65534 bytes", ("GET /" + "a" * 65536 + " HTTP/1.1\r\n" + _H + "\r\n").encode(), "414 URI Too Long"),
        ("101 headers", ("GET /ping HTTP/1.1\r\n" + _H + "".join("X-T-%d: v\r\n" % i for i in range(100)) + "\r\n").encode(),
         "431 Request Header Fields Too Large"),
        ("head past hyper's buffer", ("GET /ping HTTP/1.1\r\n" + _H + "X-Big: " + "a" * 500000 + "\r\n\r\n").encode(),
         "431 Request Header Fields Too Large"),
    ]
    for name, data, status_line in cases:
        eq(_wire(server.port, data), _protocol_error(status_line), name)


@test
def answers_limit_and_timeout_errors_with_json_and_telemetry(context):
    server = ServerProcess(context)
    port = server.port
    many = "".join("X-T-%d: v\r\n" % i for i in range(17))
    next_request = ("GET /ping?query=next HTTP/1.1\r\n" + _H + "Connection: close\r\n\r\n").encode()
    pong = ('HTTP/1.1 200 OK\r\ncontent-type: application/json; charset=utf-8\r\n' + _TELEMETRY
            + 'content-length: 33\r\nconnection: close\r\ndate: <DATE>\r\n\r\n{"message":"pong","query":"next"}')

    # maxHeaders (16 here): checked after the head, the connection stays usable
    eq(_wire(port, ("GET /ping HTTP/1.1\r\n" + _H + many + "\r\n").encode() + next_request),
       _json_error(*_HEADERS, end="") + pong + "<EOF>", "431 then a pipelined request")
    eq(_wire(port, ("GET /ping HTTP/1.1\r\n" + _H + "X-Request-Id: my-id\r\n" + many + "Connection: close\r\n\r\n").encode()),
       _json_error(*_HEADERS, connection="connection: close\r\n",
                   telemetry=_TELEMETRY.replace("standalone-<N>", "my-id")), "431 keeps the client's request id")
    # maxHeaderBytes (32 KiB) under hyper's own buffer: the JSON answer
    eq(_wire(port, ("GET /ping HTTP/1.1\r\n" + _H + "X-Big: " + "a" * 35000 + "\r\nConnection: close\r\n\r\n").encode()),
       _json_error(*_HEADERS, connection="connection: close\r\n"), "431 for header bytes")
    # an origin in corsOrigins gets its CORS headers on 413, not on 431
    cors = ("access-control-allow-origin: https://app.example\r\n"
            "access-control-allow-methods: GET, POST, PUT, PATCH, DELETE, OPTIONS\r\n"
            "access-control-allow-headers: authorization, content-type, x-request-id, traceparent\r\nvary: Origin\r\n")
    eq(_wire(port, ("POST /echo HTTP/1.1\r\n" + _H + "Origin: https://app.example\r\nContent-Length: 1025\r\n"
                    "Connection: close\r\n\r\n" + "x" * 1025).encode()),
       _json_error(*_TOO_LARGE, connection="connection: close\r\n", telemetry=_TELEMETRY + cors), "413 with CORS")
    eq(_wire(port, ("GET /ping HTTP/1.1\r\n" + _H + "Origin: https://app.example\r\n" + many + "Connection: close\r\n\r\n").encode()),
       _json_error(*_HEADERS, connection="connection: close\r\n"), "431 without CORS")
    # maxBodyBytes (1 KiB): a whole oversized body is skipped, the next request is served
    eq(_wire(port, ("POST /echo HTTP/1.1\r\n" + _H + "Content-Length: 1025\r\n\r\n" + "x" * 1025).encode() + next_request),
       _json_error(*_TOO_LARGE, end="") + pong + "<EOF>", "413 then a pipelined request")
    eq(_wire(port, ("POST /echo HTTP/1.1\r\n" + _H + "Transfer-Encoding: chunked\r\n\r\n800\r\n" + "x" * 2048
                    + "\r\n0\r\n\r\n").encode() + next_request),
       _json_error(*_TOO_LARGE, end="") + pong + "<EOF>", "chunked 413 then a pipelined request")
    eq(_wire(port, ("HEAD /echo HTTP/1.1\r\n" + _H + "Content-Length: 1025\r\nConnection: close\r\n\r\n" + "x" * 1025).encode()),
       _json_error(*_TOO_LARGE, connection="connection: close\r\n", body=False), "HEAD 413")
    eq(_wire(port, ("POST /echo HTTP/1.0\r\n" + _H + "Content-Length: 1025\r\n\r\n" + "x" * 1025).encode()),
       _json_error(*_TOO_LARGE).replace("HTTP/1.1 413", "HTTP/1.0 413"), "HTTP/1.0 413")
    # a malformed chunked body reads as too large (to_bytes)
    for name, chunk in (("bad hex", "zz\r\n"), ("missing CRLF", "5\r\nhelloXX0\r\n\r\n"), ("bare LF", "5\nhello\n0\n\n"),
                        ("65-bit size", "ffffffffffffffffff\r\nx\r\n")):
        eq(_wire(port, ("POST /echo HTTP/1.1\r\n" + _H + "Transfer-Encoding: chunked\r\n\r\n" + chunk).encode()),
           _json_error(*_TOO_LARGE), "chunked " + name)
    # bodyReadTimeoutMs (100 ms here)
    eq(_wire(port, ("POST /echo HTTP/1.1\r\n" + _H + "Content-Length: 100\r\nConnection: close\r\n\r\nx").encode()),
       _json_error(*_TIMEOUT, connection="connection: close\r\n"), "408 slow body")
    eq(_wire(port, ("POST /echo HTTP/1.1\r\n" + _H + "Transfer-Encoding: chunked\r\n\r\n1\r\nx\r\n").encode()),
       _json_error(*_TIMEOUT), "408 slow chunked body")
    eq(_wire(port, ("POST /echo HTTP/1.1\r\n" + _H + "Content-Length: 5000\r\nExpect: 100-continue\r\n\r\n").encode()),
       "HTTP/1.1 100 Continue\r\n\r\n" + _json_error(*_TIMEOUT), "408 for a declared body over the limit that never came")
    eq(_wire(port, ("POST /echo HTTP/1.1\r\n" + _H + "Transfer-Encoding: chunked\r\n\r\n800000\r\n" + "a" * 1000).encode()),
       _json_error(*_TIMEOUT), "408 for a large declared chunk under the limit so far")
    boundary = "pam-b"
    part = ("--%s\r\nContent-Disposition: form-data; name=\"d\"; filename=\"a.txt\"\r\nContent-Type: text/plain\r\n\r\nabc"
            % boundary)
    eq(_wire(port, ("POST /upload HTTP/1.1\r\n" + _H + "Content-Type: multipart/form-data; boundary=%s\r\n"
                    "Content-Length: %d\r\n\r\n%s" % (boundary, len(part) + 100, part)).encode()),
       _json_error(*_TIMEOUT), "408 slow upload")


@test
def answers_php_failures_with_the_rust_error_bodies(context):
    timeout = ServerProcess(context, {"PAM_TEST_REQUEST_TIMEOUT": "300"})
    eq(_wire(timeout.port, ("GET /disconnect-cancel HTTP/1.1\r\n" + _H + "Connection: close\r\n\r\n").encode()),
       _json_error("504 Gateway Timeout", "Gateway Timeout", "request execution exceeded its timeout",
                   connection="connection: close\r\n"), "504 for a suspended request past its timeout")
    limited = ServerProcess(context, {"PAM_TEST_MAX_RESPONSE_BYTES": "4096", "PAM_TEST_MAX_RESPONSE_CHUNK_BYTES": "1024"})
    body = '{"error":"Internal Server Error","message":"The request failed. Use the request ID to inspect server logs."}'
    eq(_wire(limited.port, ("GET /oversized-response HTTP/1.1\r\n" + _H + "Connection: close\r\n\r\n").encode()),
       "HTTP/1.1 500 Internal Server Error\r\ncontent-type: application/json; charset=utf-8\r\n" + _TELEMETRY
       + "content-length: %d\r\nconnection: close\r\ndate: <DATE>\r\n\r\n%s<EOF>" % (len(body), body),
       "500 for a response over maxResponseBytes")


@test
def websocket_handshake_rejections_carry_no_telemetry(context):
    server = ServerProcess(context)
    upgrade = "Upgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
    payload = '{"error":"Forbidden","message":"WebSocket origin is not allowed"}'
    eq(_wire(server.port, ("GET /ws HTTP/1.1\r\n" + _H + "Origin: https://evil.example\r\n" + upgrade
                           + "Sec-WebSocket-Version: 13\r\n\r\n").encode()),
       "HTTP/1.1 403 Forbidden\r\ncontent-type: application/json; charset=utf-8\r\ncontent-length: %d\r\n"
       "date: <DATE>\r\n\r\n%s<EOF>" % (len(payload), payload), "403 origin")
    eq(_wire(server.port, ("GET /ws HTTP/1.1\r\n" + _H + upgrade + "Sec-WebSocket-Version: 8\r\n\r\n").encode()),
       "HTTP/1.1 400 Bad Request\r\ncontent-length: 0\r\ndate: <DATE>\r\n\r\n<EOF>", "400 version")


def _pipelined_pong(query, connection=""):
    body = '{"message":"pong","query":"%s"}' % query
    return ("HTTP/1.1 200 OK\r\ncontent-type: application/json; charset=utf-8\r\n" + _TELEMETRY
            + "content-length: %d\r\n%sdate: <DATE>\r\n\r\n%s" % (len(body), connection, body))


def _pipelined_ping(query, close=False):
    return "GET /ping?query=%s HTTP/1.1\r\n" % query + _H + ("Connection: close\r\n" if close else "") + "\r\n"


def _read_until(stream, marker, deadline_s=5.0):
    data = b""
    end = time.monotonic() + deadline_s
    while marker not in data and time.monotonic() < end:
        chunk = stream.recv(65536)
        if not chunk:
            break
        data += chunk
    return data


@test
def answers_pipelined_requests_in_order(context):
    """Small answers to pipelined requests leave in one write when the parse
    loop stops (cork_response in c/src/http1.c). Every other answer, the
    100 Continue and a 101 must still come after the answers before them."""
    server = ServerProcess(context, {"PAM_TEST_RATE_LIMIT": "100000"})  # 100/s would answer 429 past 100
    port = server.port
    pong, ping = _pipelined_pong, _pipelined_ping
    closing = "connection: close\r\n"
    # under the 64 KiB batch, and past it and past the 16 KiB read buffer
    for count in (16, 400):
        eq(_wire(port, ("".join(ping(i) for i in range(count)) + ping("last", close=True)).encode(), wait=5.0),
           "".join(pong(i) for i in range(count)) + pong("last", closing) + "<EOF>", "%d pipelined" % count)
    # a head that cannot be parsed after two answered ones
    eq(_wire(port, (ping(0) + ping(1) + "GARBAGE\r\n\r\n").encode()),
       pong(0) + pong(1) + _protocol_error("400 Bad Request"), "400 after pipelined answers")
    # a request PHP answers later (the batch leaves first), and a stream
    for path, marker in (("/async-stream", "stream-ready"), ("/stream-blocking", "first-chunk")):
        response = _wire(port, (ping(0) + ping(1) + "GET %s HTTP/1.1\r\n" % path + _H + "\r\n"
                                + ping("after", close=True)).encode(), wait=10.0)
        ensure(response.startswith(pong(0) + pong(1) + "HTTP/1.1 200 OK\r\n"), "%s: %s" % (path, response[:900]))
        ensure(response.endswith(pong("after", closing) + "<EOF>") and response.count("HTTP/1.1 ") == 4
               and marker in response, "%s: %s" % (path, response[-900:]))
    # 100 Continue for a body that is not here yet, behind the answers before it
    stream = socket.create_connection(("127.0.0.1", port), timeout=5)
    try:
        stream.sendall((ping(0) + ping(1) + "POST /echo HTTP/1.1\r\n" + _H
                        + "Content-Type: application/json\r\nContent-Length: 7\r\nExpect: 100-continue\r\n\r\n").encode())
        eq(_normalize_wire(_read_until(stream, b"100 Continue\r\n\r\n")),
           pong(0) + pong(1) + "HTTP/1.1 100 Continue\r\n\r\n", "100 Continue after pipelined answers")
        stream.sendall(b'{"a":1}' + ping("after", close=True).encode())
        rest = _normalize_wire(_read_until(stream, b"\"after\"}"))
        ensure(rest.startswith("HTTP/1.1 200 OK\r\n") and '"body":{"a":1}' in rest and rest.endswith(pong("after", closing)),
               "echo after 100 Continue: %s" % rest)
    finally:
        stream.close()
    # a WebSocket upgrade behind an answered request
    stream = socket.create_connection(("127.0.0.1", port), timeout=5)
    try:
        stream.sendall((ping(0) + "GET /ws HTTP/1.1\r\n" + _H + "Upgrade: websocket\r\nConnection: Upgrade\r\n"
                        "Sec-WebSocket-Version: 13\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n\r\n").encode())
        data = b""
        while not re.search(rb"HTTP/1\.1 101 [^\r]*\r\n(?:[^\r]+\r\n)*\r\n", data):
            chunk = stream.recv(65536)
            if not chunk:
                break
            data += chunk
        upgraded = _normalize_wire(data)
        ensure(upgraded.startswith(pong(0) + "HTTP/1.1 101 Switching Protocols\r\n"), "upgrade: %s" % upgraded[:900])
    finally:
        stream.close()


@test
def frames_responses_and_idle_connections_like_hyper(context):
    server = ServerProcess(context)
    port = server.port
    pong = '{"message":"pong","query":null}'
    head = "content-type: application/json; charset=utf-8\r\n" + _TELEMETRY + "content-length: %d\r\n" % len(pong)
    # Connection comes before Date; HTTP/1.0 is answered in HTTP/1.0
    eq(_wire(port, ("GET /ping HTTP/1.1\r\n" + _H + "Connection: close\r\n\r\n").encode()),
       "HTTP/1.1 200 OK\r\n" + head + "connection: close\r\ndate: <DATE>\r\n\r\n" + pong + "<EOF>", "HTTP/1.1 close")
    eq(_wire(port, ("GET /ping HTTP/1.0\r\n" + _H + "\r\n").encode()),
       "HTTP/1.0 200 OK\r\n" + head + "date: <DATE>\r\n\r\n" + pong + "<EOF>", "HTTP/1.0")
    eq(_wire(port, ("GET /ping HTTP/1.0\r\n" + _H + "Connection: keep-alive\r\n\r\n").encode(), wait=1.0),
       "HTTP/1.0 200 OK\r\n" + head + "connection: keep-alive\r\ndate: <DATE>\r\n\r\n" + pong + "<EOF>",
       "HTTP/1.0 keep-alive (then the idle keep-alive closes after headerReadTimeoutMs)")
    # Content-Length beside chunked: chunked wins and the connection closes
    response = _wire(port, ("POST /echo HTTP/1.1\r\n" + _H + "Content-Length: 5\r\nTransfer-Encoding: chunked\r\n\r\n"
                            "0\r\n\r\nGET /ping HTTP/1.1\r\n" + _H + "\r\n").encode())
    ensure("\r\nconnection: close\r\n" in response and response.endswith("<EOF>") and response.count("HTTP/1.1") == 1,
           "CL + TE: %s" % response[:400])
    # a head that never completes closes without an answer (headerReadTimeoutMs)
    started = time.monotonic()
    eq(_wire(port, b"GET /ping HTTP/1.1\r\nHost:"), "<EOF>", "partial head")
    ensure(time.monotonic() - started < 1.5, "partial head kept for %.1fs" % (time.monotonic() - started))
    # a keep-alive connection waiting for its next request: the same timer
    stream = socket.create_connection(("127.0.0.1", port), timeout=5)
    try:
        stream.sendall(("GET /ping HTTP/1.1\r\n" + _H + "\r\n").encode())
        received = b""
        stream.settimeout(2)
        while pong.encode() not in received:
            chunk = stream.recv(65536)
            ensure(chunk, "closed before the answer")
            received += chunk
        started = time.monotonic()
        ensure(stream.recv(65536) == b"", "idle keep-alive answered something")
        ensure(time.monotonic() - started < 1.5, "idle keep-alive kept for %.1fs" % (time.monotonic() - started))
    finally:
        stream.close()
    # a connection that never sent a byte stays open past that timer
    stream = socket.create_connection(("127.0.0.1", port), timeout=5)
    try:
        stream.settimeout(0.6)
        try:
            data = stream.recv(1)
            ensure(False, "a fresh connection was closed after 0.6 s: %r" % data)
        except socket.timeout:
            pass
    finally:
        stream.close()


@test
def answers_http2_limit_and_timeout_errors_like_http1(context):
    try:
        import h2.config
        import h2.connection
        import h2.events
    except ImportError:
        raise Skip("needs the python3 h2 package")
    server = ServerProcess(context)

    def exchange(headers, body=None, end=True):
        stream = socket.create_connection(("127.0.0.1", server.port), timeout=5)
        stream.settimeout(0.2)
        connection = h2.connection.H2Connection(config=h2.config.H2Configuration(client_side=True, header_encoding="utf-8"))
        connection.initiate_connection()
        connection.send_headers(1, [(":method", "POST"), (":path", "/echo"), (":scheme", "http"),
                                    (":authority", "127.0.0.1")] + headers, end_stream=body is None and end)
        if body is not None:
            connection.send_data(1, body, end_stream=end)
        stream.sendall(connection.data_to_send())
        response, data, done = None, b"", False
        deadline = time.monotonic() + 3
        try:
            while not done and time.monotonic() < deadline:
                try:
                    received = stream.recv(65536)
                except socket.timeout:
                    continue
                if not received:
                    break
                for event in connection.receive_data(received):
                    if isinstance(event, h2.events.ResponseReceived):
                        response = dict(event.headers)
                    elif isinstance(event, h2.events.DataReceived):
                        data += event.data
                        connection.acknowledge_received_data(len(event.data), 1)
                    elif isinstance(event, (h2.events.StreamEnded, h2.events.StreamReset)):
                        done = True
                stream.sendall(connection.data_to_send())
        finally:
            stream.close()
        ensure(response is not None, "no HTTP/2 response")
        ensure(re.match(r"^standalone-\d+-\d+$", response.get("x-request-id", "")) is not None, "x-request-id %r" % response)
        ensure("traceparent" in response and "server-timing" in response, "telemetry %r" % response)
        return response[":status"], response.get("content-type"), data.decode()

    json_type = "application/json; charset=utf-8"
    eq(exchange([], b"x" * 2000), ("413", json_type, '{"error":"Payload Too Large","message":"request body exceeds the configured limit"}'),
       "HTTP/2 413")
    eq(exchange([("content-length", "100")], b"x", end=False),
       ("408", json_type, '{"error":"Request Timeout","message":"request body was not received before its timeout"}'), "HTTP/2 408")
    eq(exchange([("content-length", "5000")], b"x", end=False),
       ("408", json_type, '{"error":"Request Timeout","message":"request body was not received before its timeout"}'),
       "HTTP/2 declared body over the limit that never came")
    eq(exchange([("x-t-%d" % i, "v") for i in range(17)]),
       ("431", json_type, '{"error":"Request Header Fields Too Large","message":"request headers exceed the configured limit"}'),
       "HTTP/2 431")


class MultipartFixture:
    """The multipart_nesting.php fixture: what $_FILES, the PSR uploaded
    files and $_POST hold for a multipart body sent by POST, PUT or PATCH."""

    boundary = "NestingBoundary"

    def __init__(self, context, log_name, ini=(), env=None):
        require_vendor()
        self.port = free_port()
        argv = [lib.BIN]
        for setting in ini:
            argv += ["-d", setting]
        self.proc = Proc(argv + [fixture("multipart_nesting.php")], env=dict(env or {}, PAM_TEST_PORT=str(self.port)),
                         log_name=log_name)
        context.defer(self.proc.cleanup)
        deadline = time.monotonic() + 15
        while True:
            try:
                socket.create_connection(("127.0.0.1", self.port), timeout=1).close()
                break
            except OSError:
                if self.proc.exited() or time.monotonic() > deadline:
                    raise AssertionError("nesting fixture did not accept connections: %s" % self.proc.log_tail())
                time.sleep(0.02)

    def body_of(self, parts):
        """Parts are (kind, name), ("text", name, value) or ("file", name,
        filename, content_type) with None for no Content-Type header."""
        body = ""
        for kind, name, *extra in parts:
            if kind == "file":
                filename, media_type = extra or (name.split("[")[0] + ".txt", "text/plain")
                body += "--%s\r\nContent-Disposition: form-data; name=\"%s\"; filename=\"%s\"\r\n" % (
                    self.boundary, name, filename)
                if media_type is not None:
                    body += "Content-Type: %s\r\n" % media_type
                body += "\r\nhello\r\n"
            else:
                body += "--%s\r\nContent-Disposition: form-data; name=\"%s\"\r\n\r\n%s\r\n" % (
                    self.boundary, name, extra[0] if extra else "value")
        return body + "--%s--\r\n" % self.boundary

    def send(self, method, parts):
        body = self.body_of(parts)
        response = raw_request(self.port, (
            "%s /describe HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: multipart/form-data; boundary=%s\r\n"
            "Content-Length: %d\r\nConnection: close\r\n\r\n%s" % (method, self.boundary, len(body), body)
        ))
        head, _, payload = response.partition(b"\r\n\r\n")
        ensure(head.startswith(b"HTTP/1.1 200"), "%s %s: %s | %s" % (method, short(body, 80), short(head),
                                                                     self.proc.log_tail(2000)))
        return json.loads(payload)

    def reset(self):
        response = raw_request(self.port, "GET /reset HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
        return int(response.partition(b"\r\n\r\n")[2])


@test
def multipart_field_nesting_follows_max_input_nesting_level(context):
    # The runtime built $_FILES and the PSR uploaded files of a
    # multipart body in PHP with no limit on the nesting of the field name,
    # in time and memory quadratic in its depth. One 6 KB part named
    # "a" + "[]" * 3000 exhausted memory_limit and restarted the worker,
    # failing every request in flight on it. Like PHP, a file field deeper
    # than max_input_nesting_level (64 by default, counting the level of the
    # $_FILES property) is dropped with what its base name held; text fields
    # already followed PHP (treat_data).
    multipart = MultipartFixture(context, "multipart-nesting")
    proc, port, send, reset = multipart.proc, multipart.port, multipart.send, multipart.reset

    def nested(depth, base="a"):
        return base + "[]" * depth

    pid = reset()
    shallow = send("PUT", [("file", "doc")])
    eq(shallow["files"], {"doc": "doc.txt"}, "a plain file field")
    baseline = shallow["peak"]

    # The deepest file field PHP keeps: 63 brackets plus the property level.
    for method in ("POST", "PUT", "PATCH"):
        kept = send(method, [("file", nested(63))])
        eq(kept["files"], {"a": "depth 63"}, "%s: 63 levels stay in $_FILES" % method)
        eq(kept["uploads"], {"a": "depth 63"}, "%s: 63 levels stay in the PSR uploaded files" % method)
        dropped = send(method, [("file", nested(64)), ("file", "b")])
        eq(dropped["files"], {"b": "b.txt"}, "%s: 64 levels are dropped from $_FILES" % method)
        eq(dropped["uploads"], {"b": "b.txt"}, "%s: 64 levels are dropped from the PSR uploaded files" % method)

    # As in PHP, the dropped field takes what its base name held so far.
    merged = send("PUT", [("file", "a[x]"), ("file", nested(64)), ("file", "a[y]")])
    eq(merged["files"], {"a": "depth 1"}, "a[y] after the dropped field")
    eq(merged["uploads"], {"a[y]": "a.txt"}, "only a[y] stays in the PSR uploaded files")
    common = send("POST", [("file", "a[x][y]"), ("file", "a[x][]"), ("text", "t[x][y]")])
    eq(common["uploads"], {"a[x][y]": "a.txt", "a[x][0]": "a.txt"}, "common nested names are unchanged")
    eq(common["post"], {"t": "depth 2"}, "common nested text fields are unchanged")

    # The attack: one small part, deep enough to have exhausted memory_limit.
    for method in ("POST", "PUT", "PATCH"):
        for depth in (3000, 10000):
            reset()
            result = send(method, [("file", nested(depth)), ("text", nested(depth, "t")), ("file", "doc")])
            eq(result["files"], {"doc": "doc.txt"}, "%s with %d levels: the deep field is dropped" % (method, depth))
            eq(result["post"], {}, "%s with %d levels: the deep text field is dropped" % (method, depth))
            eq(result["pid"], pid, "%s with %d levels: the same worker answers" % (method, depth))
            ensure(result["peak"] < baseline + 1024 * 1024, "%s with %d levels: peak memory %d bytes, a plain upload %d"
                   % (method, depth, result["peak"], baseline))

    # A buffered body (PUT, PATCH, HTTP/2) gets the limits the transport
    # applies to a streamed POST: files beyond max_file_uploads (20) are
    # skipped, and parsing stops after max_multipart_body_parts (-1: 1000
    # max_input_vars + 20 max_file_uploads).
    many = send("PUT", [("file", "f%d" % index) for index in range(25)])
    eq(sorted(many["files"]), sorted("f%d" % index for index in range(20)), "max_file_uploads")
    late = send("PUT", [("text", "t%d" % index) for index in range(1020)] + [("file", "late")])
    eq(late["files"], {}, "a file after max_multipart_body_parts parts")
    within = send("PUT", [("text", "t%d" % index) for index in range(1019)] + [("file", "last")])
    eq(within["files"], {"last": "last.txt"}, "a file within max_multipart_body_parts parts")

    # A request in flight on the worker is not failed by the attack.
    slow = {}

    def run_slow():
        slow["response"] = raw_request(port, "GET /slow HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")

    thread = threading.Thread(target=run_slow)
    thread.start()
    time.sleep(0.2)
    send("PUT", [("file", nested(3000))])
    thread.join(10)
    ensure(slow.get("response", b"").startswith(b"HTTP/1.1 200"), "the request in flight: %s" % short(slow.get("response")))
    eq(reset(), pid, "the worker survived")

    ensure("exhausted" not in proc.log_tail(20000), "no fatal error: %s" % proc.log_tail(2000))


@test
def multipart_malformed_file_names_are_skipped_like_php(context):
    # The runtime kept a file field whose name PHP's rfc1867
    # handler refuses to repair ("never repair potential malicious user
    # input"): brackets that do not balance, or anything but "[" after a
    # "]". PHP skips that upload and, since its skip_upload flag stays set,
    # every later file part of the body; text parts still follow treat_data.
    # A name starting with "[" passes that check and is stored and counted
    # against max_file_uploads, and php_register_variable_ex() then drops it,
    # like a name nested deeper than max_input_nesting_level. Expected values
    # come from php -S (PHP 8.5.4) with the same bodies sent by POST.
    multipart = MultipartFixture(context, "multipart-malformed")
    send = multipart.send
    for method in ("POST", "PUT", "PATCH"):
        for name in ("a[b]c[d]", "a[b", "[a]", "a[[b]]", "a[b][", "a]", "x[y]z"):
            alone = send(method, [("file", name)])
            eq((alone["files"], alone["uploads"]), ({}, {}), "%s %s: not in $_FILES nor the PSR uploads" % (method, name))
        for name in ("a[b]c[d]", "a[b", "a[[b]]", "a[b][", "a]", "x[y]z"):
            after = send(method, [("file", "ok"), ("file", name), ("text", "t[x]"), ("file", "later")])
            eq(after["files"], {"ok": "ok.txt"}, "%s %s: the file before stays, the files after are skipped" % (method, name))
            eq(after["uploads"], {"ok": "ok.txt"}, "%s %s: the same PSR uploads" % (method, name))
            eq(after["post"], {"t": "depth 1"}, "%s %s: the text field after it stays" % (method, name))
        empty = send(method, [("file", "[a]"), ("file", "ok")])
        eq(empty["uploads"], {"ok": "ok.txt"}, "%s: a file after [a] stays" % method)
        kept = send(method, [("file", "k[b][c]"), ("file", "k[]"), ("file", "k2")])
        eq(kept["uploads"], {"k[b][c]": "k.txt", "k[0]": "k.txt", "k2": "k2.txt"}, "%s: well-formed names are unchanged" % method)
        # Dropped at registration, still counted against max_file_uploads (20).
        for label, name in (("[a]", "[e%d]"), ("too deep", "d%d" + "[]" * 64)):
            full = send(method, [("file", name % index) for index in range(20)] + [("file", "last")])
            eq(full["uploads"], {}, "%s: 20 %s files fill max_file_uploads" % (method, label))
            room = send(method, [("file", name % index) for index in range(19)] + [("file", "last")])
            eq(room["uploads"], {"last": "last.txt"}, "%s: 19 %s files leave room for one" % (method, label))



@test
def multipart_file_base_names_are_registered_like_php(context):
    # $_POST got the base name php_register_variable_ex()
    # registers (leading spaces dropped, "." and " " turned into "_"), and
    # $_FILES the raw one, so $_FILES["user_avatar"] was missing for
    # name="user.avatar". A file input left empty (filename="") also kept
    # the part's Content-Type, and in a buffered body (PUT, PATCH, HTTP/2)
    # it was stored as an upload with UPLOAD_ERR_OK. Expected values come
    # from php -S (PHP 8.5.4) with the same bodies sent by POST.
    multipart = MultipartFixture(context, "multipart-base-names")
    send = multipart.send
    for method in ("POST", "PUT", "PATCH"):
        for name, registered in (("a.b", "a_b"), ("a b", "a_b"), (" lead", "lead"), (".a", "_a"), ("1.5", "1_5"),
                                 ("a+b", "a+b"), ("a\tb", "a\tb"), ("plain", "plain")):
            for kind, key in (("file", "files"), ("text", "post")):
                result = send(method, [(kind, name)])
                eq(list(result[key]), [registered], "%s %s field %r" % (method, kind, name))
            eq(list(send(method, [("file", name)])["uploads"]), [registered], "%s PSR upload %r" % (method, name))
        nested = send(method, [("file", "a.b[c]"), ("file", "a b[c d]", "two.txt", "text/plain")])
        eq(nested["uploads"], {"a_b[c]": "a.b.txt", "a_b[c d]": "two.txt"}, "%s: nested keys keep dots and spaces" % method)
        for name in ("  ", " [a]"):
            dropped = send(method, [("file", name), ("file", "ok")])
            eq((dropped["files"], dropped["uploads"]), ({"ok": "ok.txt"}, {"ok": "ok.txt"}),
               "%s %r: an empty base name is not registered" % (method, name))
        # The names meet under a_b, and the last one wins, as in $_POST.
        last_nested = send(method, [("file", "a.b", "one.txt", "text/plain"), ("file", "a b[c]", "two.txt", "text/plain")])
        eq((last_nested["files"], last_nested["uploads"]), ({"a_b": "depth 1"}, {"a_b[c]": "two.txt"}),
           "%s: a.b then a b[c]" % method)
        last_plain = send(method, [("file", "a b[c]", "two.txt", "text/plain"), ("file", "a.b", "one.txt", "text/plain")])
        eq((last_plain["files"], last_plain["uploads"]), ({"a_b": "one.txt"}, {"a_b": "one.txt"}),
           "%s: a b[c] then a.b" % method)

        empty = send(method, [("file", "e", "", "text/plain")] + [("file", "n%d" % index, "", None) for index in range(20)]
                     + [("file", "last")])
        eq(empty["meta"]["e"], {"name": "", "type": "", "error": 4, "size": 0, "tmp_name": ""},
           "%s: a file input left empty" % method)
        eq(empty["meta"]["n0"], {"name": "", "type": "", "error": 4, "size": 0, "tmp_name": ""},
           "%s: an empty input without Content-Type" % method)
        eq(empty["meta"].get("last", {}).get("error"), 0, "%s: empty inputs do not count against max_file_uploads" % method)
        untyped = send(method, [("file", "u", "u.bin", None)])
        eq(untyped["meta"]["u"], {"name": "u.bin", "type": "", "error": 0, "size": 5, "tmp_name": "set"},
           "%s: a file part without Content-Type" % method)
        typed = send(method, [("file", "t", "t.png", "image/png")])
        eq(typed["meta"]["t"]["type"], "image/png", "%s: the part's Content-Type" % method)


@test
def multipart_file_limits_and_types_apply_to_buffered_bodies(context):
    # Only the transport, which streams a POST, applied
    # upload_max_filesize (UPLOAD_ERR_INI_SIZE) and the MAX_FILE_SIZE field
    # (UPLOAD_ERR_FORM_SIZE); a buffered body (PUT, PATCH, HTTP/2) stored
    # the file. PHP registers the part's Content-Type up to the
    # first ";" with only its leading spaces dropped ("text/plain" for
    # "text/plain; charset=utf-8", "image/png  " for "   image/png  "), and
    # both paths kept the parameters or trimmed the end. Expected values come
    # from php -S (PHP 8.5.4) with the same bodies sent by POST; every file
    # part holds "hello" (5 bytes). PHP checks both limits as the file grows,
    # in 5 KiB reads, so with MAX_FILE_SIZE below upload_max_filesize the
    # error of a file over both depends on where a read ends; PAM, like the
    # transport always did, reports the smaller limit's error, so that case
    # is not compared here.
    uploads = temporary_path("multipart-limits-tmp")
    os.mkdir(uploads)
    context.defer(lambda: remove(uploads))
    multipart = MultipartFixture(context, "multipart-limits", ini=["upload_max_filesize=4"], env={"TMPDIR": uploads})
    send = multipart.send
    refused = {"name": "big.txt", "type": "", "size": 0, "tmp_name": ""}
    for method in ("POST", "PUT", "PATCH"):
        over_ini = send(method, [("file", "big")])
        eq(over_ini["meta"]["big"], dict(refused, error=1), "%s: a file over upload_max_filesize" % method)
        eq(send(method, [("text", "MAX_FILE_SIZE", "10"), ("file", "big")])["meta"]["big"], dict(refused, error=1),
           "%s: upload_max_filesize below MAX_FILE_SIZE" % method)
        after = send(method, [("file", "big"), ("text", "MAX_FILE_SIZE", "2")])
        eq(after["meta"]["big"]["error"], 1, "%s: MAX_FILE_SIZE only limits the files after it" % method)
        eq(os.listdir(uploads), [], "%s: no temporary file is left for a refused upload" % method)

    within = MultipartFixture(context, "multipart-limits-within", env={"TMPDIR": uploads})
    for method in ("POST", "PUT", "PATCH"):
        over_form = within.send(method, [("text", "MAX_FILE_SIZE", "2"), ("file", "big")])
        eq(over_form["meta"]["big"], dict(refused, error=2), "%s: a file over MAX_FILE_SIZE" % method)
        eq(over_form["post"], {"MAX_FILE_SIZE": "2"}, "%s: MAX_FILE_SIZE stays in $_POST" % method)
        eq(os.listdir(uploads), [], "%s: no temporary file is left for a file over MAX_FILE_SIZE" % method)
    for method in ("POST", "PUT", "PATCH"):
        kept = within.send(method, [("text", "MAX_FILE_SIZE", " 5 "), ("file", "fits")])
        eq(kept["meta"]["fits"], {"name": "fits.txt", "type": "text/plain", "error": 0, "size": 5, "tmp_name": "set"},
           "%s: a file within both limits" % method)
        # PHP reads the field with strcasecmp() and strtoll().
        for name, value, error in (("MAX_FILE_SIZE", "0", 0), ("MAX_FILE_SIZE", "2x", 2), ("MAX_FILE_SIZE", "\t 4", 2),
                                   ("MAX_FILE_SIZE", "-1", 2), ("MAX_FILE_SIZE", "x2", 0), ("max_file_size", "2", 2),
                                   ("MAX_FILE_SIZE", "99999999999999999999", 0)):
            result = within.send(method, [("text", name, value), ("file", "f")])
            eq(result["meta"]["f"]["error"], error, "%s: %s=%r" % (method, name, value))
        reset = within.send(method, [("text", "MAX_FILE_SIZE", "2"), ("text", "MAX_FILE_SIZE", "0"), ("file", "f")])
        eq(reset["meta"]["f"]["error"], 0, "%s: the last MAX_FILE_SIZE before the file counts" % method)
        for media_type, registered in (("text/plain; charset=utf-8", "text/plain"), ("   image/png  ", "image/png  "),
                                       ("", ""), ("image/png;", "image/png"), (";q=1", "")):
            typed = within.send(method, [("file", "t", "t.bin", media_type)])
            eq((typed["meta"]["t"]["type"], typed["types"]["t"]), (registered, registered),
               "%s: Content-Type %r in $_FILES and getClientMediaType()" % (method, media_type))


@test
def psr_responses_never_split_the_response_head(context):
    # A PSR-7 implementation that validates nothing (the fixture's
    # LenientResponse) used to get its header names and values written as
    # given, so "X-A\r\nSet-Cookie: ..." as a name injected a cookie. The
    # runtime now answers 500 to a status outside 100-599, a header name
    # that is not a token and a value with CR, LF or NUL, like Pam\Http\Response.
    require_vendor()
    port = free_port()
    proc = Proc([lib.BIN, fixture("psr_lenient_response.php")], env={"PAM_TEST_PORT": str(port)},
                log_name="psr-lenient")
    context.defer(proc.cleanup)
    deadline = time.monotonic() + 15
    while True:
        try:
            socket.create_connection(("127.0.0.1", port), timeout=1).close()
            break
        except OSError:
            if proc.exited() or time.monotonic() > deadline:
                raise AssertionError("PSR fixture did not accept connections: %s" % proc.log_tail())
            time.sleep(0.02)

    def get(target):
        response = raw_request(port, "GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % target)
        head = response.partition(b"\r\n\r\n")[0]
        return head.split(b"\r\n")[0], head.lower()

    status, head = get("/fine")
    ensure(status.startswith(b"HTTP/1.1 200"), "valid PSR response: %s" % short(status))
    ensure(b"\r\nx-fine: yes" in head and b"\r\nlocation: /ok" in head, "valid headers: %s" % short(head))

    refused = {
        "name with CRLF and a second header": "/name",
        "name with a final LF": "/name-lf",
        "name with a space": "/name-space",
        "Location value with CRLF": "/redirect?next=/ok%0d%0aSet-Cookie:%20injected=1",
        "Location value with LF": "/redirect?next=/ok%0aSet-Cookie:%20injected=1",
        "value with NUL": "/value-nul",
        "status 700": "/status?s=700",
        "status 600": "/status?s=600",
        "status 99": "/status?s=99",
        "name with a space from header()": "/native-header",
    }
    for case, target in refused.items():
        status, head = get(target)
        ensure(status.startswith(b"HTTP/1.1 500"), "%s: expected 500, got %s" % (case, short(status)))
        ensure(b"set-cookie" not in head and b"injected" not in head, "%s: injected header on the wire: %s"
               % (case, short(head)))
        ensure(b"\x00" not in head, "%s: NUL on the wire: %s" % (case, short(head)))

    # A valid redirect still goes through.
    status, head = get("/redirect?next=/dashboard")
    ensure(status.startswith(b"HTTP/1.1 302") and b"\r\nlocation: /dashboard" in head, "redirect: %s" % short(head))
    log = proc.log_tail(20000)
    ensure("PSR response header name is invalid" in log, "the refusal is logged: %s" % log[-2000:])


@test
def psr_headers_with_numeric_names_reach_the_wire(context):
    # "123" is a valid header name, but PHP turns the array key
    # into an int, and the runtime (strict types) answered 500 with a
    # TypeError from strtolower(). Response and request side, HTTP/1.1 and h2c.
    require_vendor()
    curl = shutil.which("curl")
    if curl is None:
        raise Skip("curl should be installed for the HTTP/2 half of this test")
    port = free_port()
    proc = Proc([lib.BIN, fixture("psr_lenient_response.php")], env={"PAM_TEST_PORT": str(port)},
                log_name="psr-numeric")
    context.defer(proc.cleanup)
    deadline = time.monotonic() + 15
    while True:
        try:
            socket.create_connection(("127.0.0.1", port), timeout=1).close()
            break
        except OSError:
            if proc.exited() or time.monotonic() > deadline:
                raise AssertionError("PSR fixture did not accept connections: %s" % proc.log_tail())
            time.sleep(0.02)

    def get(target, extra=""):
        response = raw_request(port, "GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\n%sConnection: close\r\n\r\n"
                               % (target, extra))
        head, _, body = response.partition(b"\r\n\r\n")
        return head.split(b"\r\n")[0], head.lower(), body

    for target, body in (("/num", b"num"), ("/num-lenient", b"num-lenient")):
        status, head, received = get(target)
        ensure(status.startswith(b"HTTP/1.1 200"), "%s: expected 200, got %s; log: %s"
               % (target, short(status), proc.log_tail(2000)[-800:]))
        ensure(b"\r\n123: num" in head, "%s: numeric header on the wire: %s" % (target, short(head)))
        ensure(received.endswith(body), "%s: body %s" % (target, short(received)))

    status, head, _ = get("/num-request", "123: from-client\r\n")
    ensure(status.startswith(b"HTTP/1.1 200"), "numeric request header: expected 200, got %s; log: %s"
           % (short(status), proc.log_tail(2000)[-800:]))
    ensure(b"\r\nx-seen: from-client" in head, "the PSR request reads it: %s" % short(head))

    done = subprocess.run([curl, "--silent", "--show-error", "--http2-prior-knowledge", "--include",
                           "--header", "123: over-h2", "http://127.0.0.1:%d/num" % port,
                           "http://127.0.0.1:%d/num-request" % port],
                          stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=30)
    ensure(done.returncode == 0, "curl exited %d: %s" % (done.returncode, text(done.stderr)))
    output = text(done.stdout).lower()
    eq(output.count("http/2 200"), 2, "two h2 answers: %s" % output)
    ensure("\r\n123: num\r\n" in output, "h2 response header: %s" % output)
    ensure("\r\nx-seen: over-h2\r\n" in output, "h2 request header: %s" % output)
