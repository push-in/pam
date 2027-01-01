#!/usr/bin/env python3
"""Black-box Symfony contract for the `pam` binary: APP_RUNTIME_MODE.

Usage:
    PAM_BIN=/path/to/pam python3 tests/symfony/run.py [scenario ...]

Requires `$PAM_BIN composer install --working-dir=compat/symfony-smoke
--no-interaction --prefer-dist` first. PAM_SYMFONY_COMPAT_ROOT overrides the
application root. The application is a FrameworkBundle 8.1 release with the
CVE-2026-133762 fix: the contract checks the runtime mode Symfony reads for
each request (kernel.runtime_mode.*), which is web on Pam. Without
APP_RUNTIME_MODE, the embed SAPI counts as the CLI, and
serves_requests_as_a_web_worker fails. Servers bind 127.0.0.1 on free ports
and are stopped by exact PID.
Prints one PASS/FAIL line per scenario; exits 1 on any failure.
"""

import json
import os
import socket
import subprocess
import sys
import tempfile
import time
from pathlib import Path

REPO = Path(__file__).resolve().parents[2]
SECRET = "s3cr3t-pam-symfony-smoke"
# What a dump of the failing route would carry: the class, the message, the
# file and the application's path.
LEAKS = ("RuntimeException", "pam-smoke-boom", "Kernel.php", "symfony-smoke", SECRET)
# FrameworkBundle's production error page (HtmlErrorRenderer, error.html.php).
ERROR_PAGE = (
    "<title>An Error Occurred: Internal Server Error</title>",
    "<h1>Oops! An Error Occurred</h1>",
    'The server returned a "500 Internal Server Error".',
)


def pam_bin():
    value = os.environ.get("PAM_BIN")
    if not value:
        sys.exit("PAM_BIN must point at the pam binary")
    return value


def symfony_root():
    value = os.environ.get("PAM_SYMFONY_COMPAT_ROOT")
    return Path(value) if value else REPO / "compat/symfony-smoke"


def check(condition, message=""):
    if not condition:
        raise AssertionError(message)


def free_port():
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", 0))
        return probe.getsockname()[1]


def request(port, path):
    with socket.create_connection(("127.0.0.1", port), timeout=10) as stream:
        stream.settimeout(10)
        stream.sendall(f"GET {path} HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n".encode())
        chunks = []
        while True:
            chunk = stream.recv(65536)
            if not chunk:
                break
            chunks.append(chunk)
    return b"".join(chunks).decode("utf-8", "replace")


def body(response):
    _, separator, rest = response.partition("\r\n\r\n")
    check(separator, f"no header boundary: {response[:200]}")
    return rest


def header(response, name):
    head, _, _ = response.partition("\r\n\r\n")
    for line in head.split("\r\n")[1:]:
        key, _, value = line.partition(":")
        if key.strip().lower() == name.lower():
            return value.strip()
    return None


class SymfonyProcess:
    """`pam server.php` in production mode, kernel booted at start (or on the
    first request with boot="lazy")."""

    def __init__(self, boot="eager", runtime_mode=None, script="server.php", start=False):
        self.port = free_port()
        self.var = tempfile.TemporaryDirectory(prefix="pam-symfony-")
        env = {key: value for key, value in os.environ.items() if key != "APP_RUNTIME_MODE"}
        env.update({
            "APP_ENV": "prod",
            "APP_DEBUG": "0",
            "APP_SECRET": SECRET,
            "PAM_PORT": str(self.port),
            "PAM_SMOKE_VAR": self.var.name,
            "PAM_SMOKE_BOOT": boot,
        })
        if runtime_mode is not None:
            env["APP_RUNTIME_MODE"] = runtime_mode
        self.log = tempfile.TemporaryFile()
        # start=True: a pam start worker (the `pam` SAPI) instead of a script.
        command = [pam_bin(), "start", script, "--workers", "1"] if start else [pam_bin(), script]
        self.process = subprocess.Popen(
            command,
            cwd=symfony_root(),
            env=env,
            stdin=subprocess.DEVNULL,
            stdout=self.log,
            stderr=subprocess.STDOUT,
        )
        deadline = time.monotonic() + 30
        while time.monotonic() < deadline:
            check(self.process.poll() is None, f"pam exited: {self.output()}")
            try:
                with socket.create_connection(("127.0.0.1", self.port), timeout=0.5):
                    return
            except OSError:
                time.sleep(0.1)
        raise AssertionError(f"pam did not listen on {self.port}: {self.output()}")

    def output(self):
        self.log.seek(0)
        return self.log.read().decode("utf-8", "replace")[-3000:]

    def close(self):
        if self.process.poll() is None:
            self.process.terminate()
            try:
                self.process.wait(timeout=10)
            except subprocess.TimeoutExpired:
                self.process.kill()
                self.process.wait()
        self.log.close()
        self.var.cleanup()

    def __enter__(self):
        return self

    def __exit__(self, kind, value, traceback):
        self.close()


def mode(port):
    response = request(port, "/mode")
    check(response.startswith("HTTP/1.1 200"), response)
    return json.loads(body(response))


def serves_requests_as_a_web_worker():
    # Whether the kernel boots at start or on the first request, Symfony reads
    # every request as a web worker (kernel.runtime_mode.web and .worker, from
    # APP_RUNTIME_MODE), and the 500 of a failing route is FrameworkBundle's
    # HTML error page, the renderer of web mode, without the exception. With
    # APP_RUNTIME_MODE unset, the embed SAPI counts as the CLI: web is false.
    for boot in ("eager", "lazy"):
        with SymfonyProcess(boot) as pam:
            check(
                mode(pam.port) == {"server": "web=1&worker=1", "web": True, "worker": 1},
                f"boot={boot}: the request's runtime mode: {mode(pam.port)}",
            )
            failed = request(pam.port, "/boom")
            check(failed.startswith("HTTP/1.1 500"), f"boot={boot}: {failed[:300]}")
            check(
                (header(failed, "content-type") or "").startswith("text/html"),
                f"boot={boot}: the error page is not HTML: {header(failed, 'content-type')}",
            )
            missing = [marker for marker in ERROR_PAGE if marker not in body(failed)]
            check(not missing, f"boot={boot}: not FrameworkBundle's error page, missing {missing}: {body(failed)[:400]}")
            leaked = [needle for needle in LEAKS if needle in failed]
            check(not leaked, f"boot={boot}: the error response carries {leaked}: {body(failed)[:400]}")


def keeps_the_runtime_mode_the_application_sets():
    # The application's own APP_RUNTIME_MODE wins (here from the process
    # environment): Pam adds the variable only when the application has none.
    with SymfonyProcess(runtime_mode="web=0") as pam:
        check(
            mode(pam.port) == {"server": "web=0", "web": False, "worker": 0},
            f"the application's web=0 was not kept: {mode(pam.port)}",
        )


def leaves_scripts_and_their_children_in_cli_mode():
    # Only HTTP requests get the variable, in $_SERVER: a script run by `pam`
    # or `pam exec`, and the processes it starts, see none.
    with tempfile.TemporaryDirectory(prefix="pam-symfony-script-") as directory:
        script = Path(directory) / "probe.php"
        script.write_text(
            "<?php\n"
            "echo json_encode([getenv('APP_RUNTIME_MODE'), $_SERVER['APP_RUNTIME_MODE'] ?? null,"
            " $_ENV['APP_RUNTIME_MODE'] ?? null, trim((string) shell_exec('printenv APP_RUNTIME_MODE'))]);\n"
        )
        env = {key: value for key, value in os.environ.items() if key != "APP_RUNTIME_MODE"}
        for command in ([pam_bin(), str(script)], [pam_bin(), "exec", str(script)]):
            result = subprocess.run(command, env=env, capture_output=True, text=True, timeout=60)
            check(result.returncode == 0, f"{command[1:]}: {result.stdout}{result.stderr}")
            seen = json.loads(result.stdout.strip().splitlines()[-1])
            check(seen == [False, None, None, ""], f"{command[1:]} saw APP_RUNTIME_MODE: {seen}")


def sends_the_response_before_kernel_terminate():
    # native.php: Response::send() calls fastcgi_finish_request(), so the
    # 300 ms kernel.terminate listener of /terminate-work runs after the client
    # has the response; the next request waits for it (one worker).
    with SymfonyProcess(script="native.php") as pam:
        request(pam.port, "/mode")  # warm the route cache
        started = time.monotonic()
        response = request(pam.port, "/terminate-work")
        answered = time.monotonic() - started
        check(response.startswith("HTTP/1.1 201"), response[:300])
        check(header(response, "x-smoke") == "terminate", response[:300])
        check(body(response) == "sent", response[:300])
        check(answered < 0.15, f"the response waited for kernel.terminate: {answered:.3f}s")
        counted = json.loads(body(request(pam.port, "/terminated")))
        waited = time.monotonic() - started
        check(counted == {"terminated": 1}, f"kernel.terminate did not run: {counted}")
        check(waited >= 0.29, f"the next request did not wait for kernel.terminate: {waited:.3f}s")
        print(f"  /terminate-work answered in {answered * 1000:.1f} ms; next request at {waited * 1000:.0f} ms", flush=True)


def event_arrivals(port, path):
    """Seconds from the request to each `data:` line of a text/event-stream."""
    arrivals = []
    started = time.monotonic()
    with socket.create_connection(("127.0.0.1", port), timeout=10) as stream:
        stream.settimeout(10)
        stream.sendall(f"GET {path} HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n".encode())
        received = b""
        while True:
            chunk = stream.recv(65536)
            if not chunk:
                break
            at = time.monotonic() - started
            received += chunk
            arrivals += [at] * (chunk.count(b"\ndata: ") + chunk.startswith(b"data: "))
    return received.decode("utf-8", "replace"), arrivals


def streams_server_sent_events_from_a_pam_start_worker():
    # A pam start worker reports the `pam` SAPI, so EventStreamResponse flushes
    # each event (under `embed` it skips flush() and the 3 events left together
    # after 600 ms); a buffered Response and fastcgi_finish_request() as before.
    with SymfonyProcess(script="native.php", start=True) as pam:
        check(mode(pam.port)["web"] is True, f"runtime mode: {mode(pam.port)}")
        response, arrivals = event_arrivals(pam.port, "/events")
        check(response.startswith("HTTP/1.1 200"), response[:300])
        check((header(response, "content-type") or "").startswith("text/event-stream"), response[:300])
        check(body(response).count("data: tick ") == 3, response[:600])
        check(len(arrivals) == 3, f"events seen: {arrivals} in {response[:600]!r}")
        check(arrivals[0] < 0.15, f"the first event waited for the others: {arrivals}")
        gaps = [later - earlier for earlier, later in zip(arrivals, arrivals[1:])]
        check(all(gap >= 0.25 for gap in gaps), f"the events did not leave one by one: {arrivals}")
        started = time.monotonic()
        response = request(pam.port, "/terminate-work")
        answered = time.monotonic() - started
        check(response.startswith("HTTP/1.1 201") and body(response) == "sent", response[:300])
        check(answered < 0.15, f"the response waited for kernel.terminate: {answered:.3f}s")
        print("  /events at " + ", ".join(f"{at * 1000:.0f}" for at in arrivals) + " ms", flush=True)


SCENARIOS = [
    serves_requests_as_a_web_worker,
    sends_the_response_before_kernel_terminate,
    streams_server_sent_events_from_a_pam_start_worker,
    keeps_the_runtime_mode_the_application_sets,
    leaves_scripts_and_their_children_in_cli_mode,
]


def main():
    pam_bin()
    selected = set(sys.argv[1:])
    failures = 0
    for scenario in SCENARIOS:
        if selected and scenario.__name__ not in selected:
            continue
        started = time.monotonic()
        try:
            scenario()
        except Exception as error:  # noqa: BLE001 - report every scenario
            failures += 1
            print(f"FAIL {scenario.__name__} ({time.monotonic() - started:.1f}s)\n  {type(error).__name__}: {error}", flush=True)
        else:
            print(f"PASS {scenario.__name__} ({time.monotonic() - started:.1f}s)", flush=True)
    sys.exit(1 if failures else 0)


if __name__ == "__main__":
    main()
