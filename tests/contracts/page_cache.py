"""Ports of tests/page_cache.rs: the edge page cache never serves a response
produced for one user to another, collapses anonymous misses, keeps stale
copies on failed revalidations and purges every worker."""

import os
import socket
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


# --------------------------------------------------------------------------
# Remaining tests/page_cache.rs ports


def calls(response):
    return response.json()["calls"]


@test
def serves_public_responses_without_php_and_answers_conditionals(context):
    server = Server(context)
    target = "/page?%s" % PUBLIC
    first = server.get(target)
    eq(first.status, 200, "first status")
    eq(first.cache(), "MISS", "first x-pam-cache")
    second = server.get(target)
    eq(second.cache(), "HIT", "second x-pam-cache")
    eq(calls(second), calls(first), "a hit never reaches PHP")
    eq(second.body, first.body, "hit body")
    eq(second.header("age"), "0", "age")
    etag = second.header("etag")
    ensure(etag is not None, "stored responses carry an ETag: %r" % second.headers)

    not_modified = server.get(target, [("If-None-Match", etag)])
    eq(not_modified.status, 304, "If-None-Match status")
    eq(not_modified.body, b"", "304 body")
    eq(not_modified.header("etag"), etag, "304 etag")

    # A non-matching conditional miss fills the cache.
    fresh_target = "/fresh?%s" % PUBLIC
    eq(server.get(fresh_target, [("If-None-Match", '"nope"')]).status, 200, "conditional miss status")
    full = server.get(fresh_target)
    eq(full.cache(), "HIT", "after a conditional miss")
    ensure(full.body, "empty body after a conditional miss")

    # An application that answers 304 itself still does on a miss; the 304
    # is not stored and the next full response is.
    app_etag = "/app-etag?%s&etag=v1" % PUBLIC
    revalidated = server.get(app_etag, [("If-None-Match", '"v1"')])
    eq(revalidated.status, 304, "application 304")
    eq(revalidated.cache(), "MISS", "application 304 x-pam-cache")
    eq(server.get(app_etag).cache(), "MISS", "the 304 was stored")
    stored = server.get(app_etag)
    eq(stored.cache(), "HIT", "stored full response")
    eq(stored.header("etag"), '"v1"', "stored etag")
    eq(server.get(app_etag, [("If-None-Match", '"v1"')]).status, 304, "conditional hit")

    head = get(server.port, target, method="HEAD")
    eq(head.status, 200, "HEAD status")
    eq(head.cache(), "HIT", "HEAD x-pam-cache")
    eq(head.body, b"", "HEAD body")
    eq(head.header("content-length"), str(len(first.body)), "HEAD content-length")

    hits = server.metric("pam_http_response_cache_hits_total")
    ensure(hits >= 3, "pam_http_response_cache_hits_total=%d, expected >= 3" % hits)
    eq(server.metric("pam_http_response_cache_not_modified_total"), 2, "pam_http_response_cache_not_modified_total")
    entries = server.metric("pam_http_response_cache_entries")
    ensure(entries >= 2, "pam_http_response_cache_entries=%d, expected >= 2" % entries)


@test
def never_stores_or_serves_cookie_and_authorization_requests_by_default(context):
    server = Server(context)
    target = "/account?%s" % PUBLIC
    alice = server.get(target, [("Cookie", "session=alice")])
    eq(alice.cache(), "BYPASS", "alice")
    eq(alice.json()["session"], "alice", "alice session")
    anonymous = server.get(target)
    eq(anonymous.cache(), "MISS", "the cookie response was not stored")
    eq(anonymous.json()["session"], None, "anonymous session")
    bob = server.get(target, [("Cookie", "session=bob")])
    eq(bob.cache(), "BYPASS", "a stored page is not served to a cookie request")
    eq(bob.json()["session"], "bob", "bob session")

    token = server.get(target, [("Authorization", "Bearer alice")])
    eq(token.cache(), "BYPASS", "authorization")
    eq(token.json()["authorization"], "Bearer alice", "authorization echo")
    eq(server.get(target, [("Cookie", "")]).cache(), "BYPASS", "empty cookie")
    hit = server.get(target)
    eq(hit.cache(), "HIT", "anonymous hit")
    eq(hit.json()["authorization"], None, "hit authorization")
    eq(hit.json()["session"], None, "hit session")


@test
def never_stores_private_set_cookie_or_unmarked_responses(context):
    server = Server(context, {"PAM_PC_ALLOW_COOKIES": "1"})
    for query in [
        "cc=private,%20max-age=60",
        "cc=public,%20s-maxage=60,%20private",
        "cc=no-store",
        "cc=s-maxage=60,%20no-cache",
        "cc=max-age=60",
        "x=unmarked",
        "cc=public,%20s-maxage=60&setcookie=1",
        "cc=public,%20s-maxage=60&vary=*",
        "cc=public,%20s-maxage=60&status=500",
        "cc=public,%20s-maxage=60&status=401",
        "cc=public,%20s-maxage=60&status=302",
    ]:
        target = "/private?%s" % query
        alice = server.get(target, [("Cookie", "session=alice")])
        bob = server.get(target, [("Cookie", "session=bob")])
        ensure(bob.cache() != "HIT", "%s: bob got a HIT" % query)
        eq(bob.json()["session"], "bob", query)
        ensure(calls(bob) > calls(alice), "%s: bob reached PHP (%s <= %s)" % (query, calls(bob), calls(alice)))
        if "setcookie" in query:
            cookie = bob.header("set-cookie") or ""
            ensure("fresh-%d" % calls(bob) in cookie, "%s: set-cookie %r" % (query, cookie))
    eq(server.metric("pam_http_response_cache_entries"), 0, "pam_http_response_cache_entries")


@test
def vary_on_cookie_keeps_sessions_apart_when_cookies_are_allowed(context):
    server = Server(context, {"PAM_PC_ALLOW_COOKIES": "1"})
    target = "/dashboard?%s&vary=Cookie" % PUBLIC
    for _ in range(3):
        for user in ("alice", "bob", "carol"):
            eq(server.get(target, [("Cookie", "session=%s" % user)]).json()["session"], user, user)
    anonymous = server.get(target)
    eq(anonymous.json()["session"], None, "anonymous session")
    eq(anonymous.cache(), "MISS", "anonymous x-pam-cache")
    alice_again = server.get(target, [("Cookie", "session=alice")])
    eq(alice_again.cache(), "HIT", "alice again")
    eq(alice_again.json()["session"], "alice", "alice again session")


@test
def response_vary_and_forwarded_headers_partition_the_cache(context):
    server = Server(context)
    target = "/tenant?%s&vary=X-Tenant,%%20Accept-Language" % PUBLIC
    acme = server.get(target, [("X-Tenant", "acme"), ("Accept-Language", "en")])
    globex = server.get(target, [("X-Tenant", "globex"), ("Accept-Language", "en")])
    acme_pt = server.get(target, [("X-Tenant", "acme"), ("Accept-Language", "pt")])
    none = server.get(target)
    eq(globex.json()["tenant"], "globex", "globex tenant")
    eq(acme_pt.json()["language"], "pt", "acme pt language")
    eq(none.json()["tenant"], None, "no tenant")
    for name, response in (("globex", globex), ("acme_pt", acme_pt), ("none", none)):
        eq(response.cache(), "MISS", name)
    acme_again = server.get(target, [("X-Tenant", "acme"), ("Accept-Language", "en")])
    eq(acme_again.cache(), "HIT", "acme again")
    eq(calls(acme_again), calls(acme), "acme again calls")
    eq(server.get(target, [("X-Tenant", "ACME"), ("Accept-Language", "en")]).cache(), "MISS",
       "vary values match byte for byte")

    poisoned_target = "/links?%s" % PUBLIC
    poisoned = server.get(poisoned_target, [("X-Forwarded-Host", "evil.test")])
    eq(poisoned.json()["forwardedHost"], "evil.test", "forwardedHost")
    clean = server.get(poisoned_target)
    eq(clean.cache(), "MISS", "unkeyed forwarded headers cannot poison")
    eq(clean.json()["forwardedHost"], None, "clean forwardedHost")
    other_host = server.get(poisoned_target, [("Host", "other.test")])
    eq(other_host.cache(), "MISS", "other host")
    eq(other_host.json()["host"], "other.test", "other host echo")


@test
def query_normalization_never_merges_different_php_inputs(context):
    server = Server(context)
    first = server.get("/q?a=1&b=2&%s" % PUBLIC)
    reordered = server.get("/q?%s&b=2&utm_source=mail&a=1" % PUBLIC)
    eq(reordered.cache(), "HIT", "reordered query")
    eq(calls(reordered), calls(first), "reordered calls")
    for left, right in (("a=1&a=2", "a=2&a=1"), ("x[]=1&x[]=2", "x[]=2&x[]=1"), ("a.b=1&a_b=2", "a_b=2&a.b=1")):
        left_response = server.get("/q?%s&%s" % (PUBLIC, left))
        right_response = server.get("/q?%s&%s" % (PUBLIC, right))
        eq(right_response.cache(), "MISS", left)
        ensure(left_response.json()["query"] is not None, "%s: query is null" % left)


@test
def stale_while_revalidate_answers_at_once_and_refreshes_in_the_background(context):
    server = Server(context)
    target = "/swr?cc=public,%20s-maxage=1,%20stale-while-revalidate=30&delay=300"
    first = server.get(target)
    time.sleep(1.1)
    started = time.monotonic()
    stale = server.get(target)
    elapsed = time.monotonic() - started
    ensure(elapsed < 0.25, "stale answers at once (took %.3fs, limit 0.25s)" % elapsed)
    eq(stale.cache(), "STALE", "x-pam-cache after expiry")
    eq(calls(stale), calls(first), "stale calls")
    deadline = time.monotonic() + 5
    while True:
        response = server.get(target)
        if response.cache() == "HIT" and calls(response) > calls(first):
            break
        ensure(time.monotonic() < deadline, "background revalidation never landed")
        time.sleep(0.05)
    eq(server.metric("pam_http_response_cache_revalidations_total"), 1, "pam_http_response_cache_revalidations_total")


@test
def purges_by_tag_url_and_all_from_php(context):
    server = Server(context)
    product = "/products/42?%s&tags=products,product:42" % PUBLIC
    listing = "/products?%s&tags=products" % PUBLIC
    home = "/?%s&tags=home" % PUBLIC
    for target in (product, listing, home):
        server.get(target)
        eq(server.get(target).cache(), "HIT", target)
    ensure(server.get(product).header("pam-cache-tags") is None, "tags never leak")

    eq(server.get("/purge?tag=product:42").json()["purged"], 1, "purge tag=product:42")
    eq(server.get(product).cache(), "MISS", "product after the tag purge")
    eq(server.get(listing).cache(), "HIT", "list after the tag purge")

    eq(server.get("/purge?url=/products*").json()["purged"], 2, "purge url=/products*")
    eq(server.get(listing).cache(), "MISS", "list after the url purge")
    eq(server.get(home).cache(), "HIT", "home after the url purge")

    purged = server.get("/purge?all=1").json()["purged"]
    ensure(purged >= 2, "purge all=1 purged %r, expected >= 2" % purged)
    eq(server.get(home).cache(), "MISS", "home after purging all")

    invalid = server.get("/purge-invalid").json()
    ensure("invalid cache tag" in (invalid.get("error") or ""), "/purge-invalid: %r" % invalid)
    purges = server.metric("pam_http_response_cache_purges_total")
    ensure(purges >= 3, "pam_http_response_cache_purges_total=%d, expected >= 3" % purges)


@test
def a_hit_still_being_written_keeps_its_bytes_across_purges(context):
    # A HIT sends the bytes of the cache entry itself (no copy): a client that
    # reads slowly still gets the page it asked for when the entry is purged,
    # and a new version stored, before the transport wrote it all.
    server = Server(context, {"PAM_PC_COMPRESS": "0"})
    target = "/big?%s&size=8000000" % PUBLIC
    server.get(target)
    first = server.get(target)
    eq(first.cache(), "HIT", "second request")
    slow = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    context.defer(slow.close)
    slow.setsockopt(socket.SOL_SOCKET, socket.SO_RCVBUF, 65536)  # before connect: a small window
    slow.settimeout(30)
    slow.connect(("127.0.0.1", server.port))
    slow.sendall(("GET %s HTTP/1.1\r\nHost: example.com\r\nConnection: close\r\n\r\n" % target).encode("latin-1"))
    started = slow.recv(1024)
    ensure(started.startswith(b"HTTP/1.1 200"), "slow HIT: %r" % started[:200])
    time.sleep(0.2)  # most of the 8 MB waits in the transport's queue
    ensure(server.get("/purge?all=1").json()["purged"] >= 1, "purge all")
    for _ in range(3):
        newer = server.get(target)  # a MISS stores a new version, then HITs
    eq(newer.cache(), "HIT", "the new version")
    ensure(newer.json()["calls"] != first.json()["calls"], "PHP built a new version after the purge")
    raw = started + lib.read_to_end(slow)
    eq(lib.Response(raw).body, first.body, "the slow client's body")


@test
def a_hit_still_being_written_keeps_its_bytes_across_evictions(context):
    # Same as above, but the entry leaves the cache by eviction: three new
    # 8 MB pages push it out of a 20 MB cache while the slow client still
    # owes most of its bytes, and their memory can take its place.
    server = Server(context, {"PAM_PC_COMPRESS": "0", "PAM_PC_MAX_BYTES": str(20_000_000)})
    target = "/big?%s&size=8000000" % PUBLIC
    server.get(target)
    first = server.get(target)
    eq(first.cache(), "HIT", "second request")
    evictions = server.metric("pam_http_response_cache_evictions_total")
    slow = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    context.defer(slow.close)
    slow.setsockopt(socket.SOL_SOCKET, socket.SO_RCVBUF, 65536)  # before connect: a small window
    slow.settimeout(30)
    slow.connect(("127.0.0.1", server.port))
    slow.sendall(("GET %s HTTP/1.1\r\nHost: example.com\r\nConnection: close\r\n\r\n" % target).encode("latin-1"))
    started = slow.recv(1024)
    ensure(started.startswith(b"HTTP/1.1 200"), "slow HIT: %r" % started[:200])
    time.sleep(0.2)  # most of the 8 MB waits in the transport's queue
    for version in range(3):
        other = "/big-%d?%s&size=8000000" % (version, PUBLIC)
        server.get(other)
        eq(server.get(other).cache(), "HIT", "stored %s" % other)
    ensure(server.metric("pam_http_response_cache_evictions_total") >= evictions + 2, "the new pages evicted")
    eq(server.get(target).cache(), "MISS", "the slow client's entry was evicted")
    raw = started + lib.read_to_end(slow)
    eq(lib.Response(raw).body, first.body, "the slow client's body")


@test
def precompressed_variants_are_negotiated(context):
    server = Server(context)
    target = "/big?%s&size=20000" % PUBLIC
    identity = server.get(target)
    deadline = time.monotonic() + 5
    while True:
        brotli = server.get(target, [("Accept-Encoding", "gzip, br")])
        if brotli.header("content-encoding") == "br":
            break
        ensure(time.monotonic() < deadline, "brotli variant never appeared")
        time.sleep(0.02)
    ensure(len(brotli.body) < len(identity.body) // 4,
           "brotli body %d bytes vs identity %d bytes" % (len(brotli.body), len(identity.body)))
    ensure("accept-encoding" in (brotli.header("vary") or "").lower(), "vary %r" % brotli.header("vary"))
    eq(server.get(target, [("Accept-Encoding", "gzip")]).header("content-encoding"), "gzip", "gzip variant")
    plain = server.get(target, [("Accept-Encoding", "identity")])
    eq(plain.header("content-encoding"), None, "identity content-encoding")
    eq(plain.body, identity.body, "identity body")


@test
def memory_stays_bounded_under_a_cache_busting_load(context):
    max_bytes = 256 * 1024
    server = Server(context, {"PAM_PC_MAX_BYTES": str(max_bytes), "PAM_PC_COMPRESS": "0"})
    for index in range(3000):
        eq(server.get("/bust/%d?%s&size=4000" % (index, PUBLIC)).status, 200, "/bust/%d" % index)
    size = server.metric("pam_http_response_cache_bytes")
    ensure(size <= max_bytes, "%d > %d" % (size, max_bytes))
    evictions = server.metric("pam_http_response_cache_evictions_total")
    ensure(evictions > 2500, "pam_http_response_cache_evictions_total=%d, expected > 2500" % evictions)
