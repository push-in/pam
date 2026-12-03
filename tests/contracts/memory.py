"""Ports of tests/memory.rs (request cleanup keeps fibers, context and RSS
bounded)."""

import socket
import sys
import time

from lib import Proc, ensure, fixture, free_port, require_vendor, short, test
import lib


class MemoryServer:
    def __init__(self, context):
        require_vendor()
        self.port = free_port()
        self.proc = Proc(
            [lib.BIN, fixture("server.php")],
            env={"PAM_TEST_PORT": str(self.port), "PAM_TEST_RATE_LIMIT": "0"},
            log_name="memory-server",
        )
        context.defer(self.proc.cleanup)
        # Rust: /ping answers 200 within 5 s; a booting C server gets 15 s.
        deadline = time.monotonic() + 15
        while time.monotonic() < deadline:
            try:
                self.request("/ping")
                return
            except (AssertionError, OSError):
                pass
            if self.proc.exited():
                raise AssertionError("memory-test server exited early: %s" % self.proc.log_tail())
            time.sleep(0.02)
        raise AssertionError("memory-test server did not become ready: %s" % self.proc.log_tail())

    def request(self, path):
        stream = socket.create_connection(("127.0.0.1", self.port), timeout=2)
        stream.settimeout(2)
        try:
            stream.sendall(("GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n" % path).encode())
            chunks = []
            while True:
                data = stream.recv(65536)
                if not data:
                    break
                chunks.append(data)
        finally:
            stream.close()
        response = b"".join(chunks).decode("utf-8")
        if not response.startswith("HTTP/1.1 200 OK"):
            raise AssertionError("%s: %s" % (path, short(response)))
        return response

    def rss_bytes(self):
        with open("/proc/%d/status" % self.proc.pid) as handle:
            for line in handle:
                if line.startswith("VmRSS:"):
                    return int(line.split()[1]) * 1024
        raise AssertionError("VmRSS must be available on Linux")


@test
def request_cleanup_keeps_fibers_context_and_rss_bounded(context):
    server = MemoryServer(context)

    for _ in range(100):
        server.request("/abandon-async")
        state = server.request("/runtime-state")
        ensure('"fibers":0' in state, state)
        ensure('"context":null' in state, state)

    for _ in range(1000):
        server.request("/memory-cycle")
    baseline = server.rss_bytes()
    samples = []
    for request in range(1, 10001):
        server.request("/memory-cycle")
        if request % 1000 == 0:
            samples.append(server.rss_bytes())

    highest = max(samples) if samples else baseline
    growth = max(0, highest - baseline)
    sys.stderr.write(
        "memory soak: baseline=%d MiB highest=%d MiB growth=%d MiB samples=%s\n"
        % (baseline >> 20, highest >> 20, growth >> 20, samples)
    )
    ensure(
        growth <= 32 * 1024 * 1024,
        "RSS grew by %d MiB after warmup; baseline=%d samples=%s" % (growth >> 20, baseline, samples),
    )

    metrics = server.request("/metrics")
    ensure("pam_php_fibers 0" in metrics, short(metrics, 3000))
