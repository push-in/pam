"""Ports of tests/page_cache.rs: the edge page cache never serves a response
produced for one user to another, collapses anonymous misses, keeps stale
copies on failed revalidations and purges every worker."""

import os
import threading
import time

from lib import (Gap, Proc, eq, ensure, fixture, free_port, get, metric_line, run_pam, run_threads,
                 temporary_path, remove, test, c_core_refused, text)
import lib

PUBLIC = "cc=public,%20s-maxage=60"


class Server:
    def __init__(self, context, environment=None, start_arguments=None):
        self.port = free_port()
        self.token = "%d-%d-%d" % (os.getpid(), self.port, time.monotonic_ns())
        env = {"PAM_TEST_PORT": str(self.port), "PAM_PC_TOKEN": self.token}
        env.update(environment or {})
        argv = [lib.BIN] + (start_arguments or [fixture("page_cache.php")])
        self.proc = Proc(argv, env=env, log_name="page-cache")
        context.defer(self.proc.cleanup)
        self.wait_for_port()

    def wait_for_port(self):
        """Waits until this test's own server answers on the port (15 s)."""
        deadline = time.monotonic() + 15
        needle = '"token":"%s"' % self.token
        while time.monotonic() < deadline:
            try:
                raw = lib.raw_request(
                    self.port, "GET /__ready HTTP/1.1\r\nHost: ready\r\nConnection: close\r\n\r\n", timeout=5
                )
                if needle in text(raw):
                    return
            except OSError:
                pass
            if self.proc.exited():
                raise AssertionError("PAM stopped before accepting connections: %s" % self.proc.log_tail())
            time.sleep(0.02)
        raise AssertionError("PAM did not accept connections in time: %s" % self.proc.log_tail())

    def get(self, target, headers=()):
        return get(self.port, target, headers, timeout=30)

    def metric(self, name):
        response = get(self.port, "/metrics")
        body = text(response.body)
        value = metric_line(body, name)
        ensure(value is not None, "metric %s missing:\n%s" % (name, body[:2000]))
        return int(float(value))


@test
def concurrent_misses_of_different_users_never_cross(context):
    server = Server(context, {"PAM_PC_ALLOW_COOKIES": "1"})
    for round_number, query in enumerate(
        [
            "cc=private,%20max-age=60&delay=50",
            "cc=public,%20s-maxage=60&vary=Cookie&delay=50",
            "cc=public,%20s-maxage=60&setcookie=1&delay=50",
        ]
    ):
        barrier = threading.Barrier(24)
        target = "/race%d?%s" % (round_number, query)

        def client(user, target=target, barrier=barrier):
            barrier.wait()
            session = "user%d" % user
            response = server.get(target, [("Cookie", "session=%s" % session)])
            eq(response.status, 200, target)
            eq(response.json()["session"], session, target)

        run_threads([lambda user=user: client(user) for user in range(24)])


@test
def concurrent_anonymous_misses_collapse_into_one_php_call(context):
    server = Server(context)
    target = "/collapse?%s&delay=200" % PUBLIC
    barrier = threading.Barrier(32)

    def client():
        barrier.wait()
        return server.get(target).json()["calls"]

    calls = run_threads([client] * 32)
    ensure(all(call == calls[0] for call in calls), "one PHP execution served all: %r" % calls)
    collapsed = server.metric("pam_http_response_cache_collapsed_total")
    ensure(collapsed >= 1, "pam_http_response_cache_collapsed_total=%d, expected >= 1" % collapsed)

    # Uncacheable answers stop collapsing: these run concurrently.
    target = "/no-collapse?cc=private&delay=200"
    server.get(target)
    started = time.monotonic()
    calls = run_threads([lambda: server.get(target).json()["calls"]] * 8)
    distinct = sorted(set(calls))
    eq(len(distinct), 8, "each uncacheable request reached PHP (calls %r)" % calls)
    elapsed = time.monotonic() - started
    ensure(elapsed < 1.2, "8 uncacheable 200 ms requests took %.3fs (limit 1.2s)" % elapsed)


@test
def failed_revalidations_keep_serving_the_stale_copy(context):
    server = Server(context)
    target = "/flaky?cc=public,%20s-maxage=1,%20stale-while-revalidate=30&fail=2"
    first = server.get(target)
    time.sleep(1.1)
    eq(server.get(target).cache(), "STALE", "x-pam-cache after expiry")
    time.sleep(0.2)
    still = server.get(target)
    eq(still.cache(), "STALE", "a 5xx revalidation keeps the stale copy")
    eq(still.json()["calls"], first.json()["calls"], "calls of the stale copy")


@test
def purges_reach_every_worker_of_a_cluster(context):
    server = Server(
        context,
        start_arguments=["start", fixture("page_cache.php"), "--workers", "3", "--startup-timeout", "10000"],
    )
    target = "/shared?%s&tags=catalog" % PUBLIC
    # Warm every worker: new connections spread over the workers.
    warmed = {}
    deadline = time.monotonic() + 15
    while len(warmed) < 3:
        ensure(time.monotonic() < deadline, "only %d workers answered" % len(warmed))
        body = server.get(target).json()
        warmed[body["worker"]] = body["calls"]
    before = set(warmed.items())

    purged = server.get("/purge?tag=catalog").json()
    eq(purged["purged"], 1, "the purging worker dropped its copy")
    time.sleep(0.25)
    for _ in range(60):
        body = server.get(target).json()
        served = (body["worker"], body["calls"])
        ensure(served not in before, "worker %s served a purged page (calls %s)" % served)


@test
def cli_purges_reach_a_running_server_through_the_invalidation_log(context):
    directory = temporary_path("pc-cli")
    remove(directory)
    context.defer(lambda: remove(directory))
    log = os.path.join(directory, "invalidations.log")
    server = Server(context, {"PAM_PC_LOG": log})
    target = "/cli?%s&tags=products" % PUBLIC
    server.get(target)
    eq(server.get(target).cache(), "HIT", "warmed page")
    code, _, stderr = run_pam(["cache:purge", "--tag=products", "--log", log])
    if code != 0 and c_core_refused(stderr):
        raise Gap("`pam cache:purge` is refused: %s" % text(stderr).strip().splitlines()[0])
    ensure(code == 0, "pam cache:purge exited %d: %s" % (code, text(stderr)))
    time.sleep(0.15)
    # The first request after the poll interval applies the log.
    deadline = time.monotonic() + 2
    while server.get(target).cache() == "HIT":
        ensure(time.monotonic() < deadline, "CLI purge never applied")
        time.sleep(0.05)
    code, _, _ = run_pam(["cache:purge", "--tag=bad tag", "--log", log])
    ensure(code != 0, "an invalid tag must fail")
