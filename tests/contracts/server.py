"""Ports of tests/server.rs (single-process server built on
tests/fixtures/server.php)."""

import json
import os
import socket
import threading
import time

from lib import (Proc, eq, ensure, first_line, fixture, free_port, raw_request, remove, require_vendor,
                 response_json, run_threads, short, temporary_path, test, text)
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
                raise AssertionError("Pam server stopped before accepting connections: %s" % self.proc.log_tail())
            time.sleep(0.02)
        raise AssertionError("Pam server did not accept connections in time: %s" % self.proc.log_tail())

    def http_request(self, request, timeout=30.0):
        return raw_request(self.port, request, timeout)


PING = "GET /ping HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n"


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
