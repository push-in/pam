"""Ports of tests/dev.rs (pam dev reloads the PHP process after a file
change)."""

import json
import os
import signal
import socket
import subprocess
import time

from lib import eq, ensure, free_port, remove, temporary_path, test
import lib


def _php_source(version):
    return """<?php

use Pam\\Http\\Request;
use Pam\\Http\\Response;
use Pam\\Http\\Server;

Server::create(static fn (Request $request, Response $response) =>
    $request->path === '/version'
        ? $response->json(['version' => '%s'])
        : $response->json(['error' => 'Not Found'], 404)
)->listen((int) getenv('PAM_TEST_PORT'));
""" % version


def _http_get(port):
    stream = socket.create_connection(("127.0.0.1", port), timeout=5)
    stream.settimeout(5)
    try:
        stream.sendall(b"GET /version HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
        chunks = []
        while True:
            data = stream.recv(65536)
            if not data:
                break
            chunks.append(data)
    finally:
        stream.close()
    return b"".join(chunks).decode("utf-8", "replace")


class DevProcess:
    def __init__(self, context):
        self.directory = temporary_path("dev-test")
        os.mkdir(self.directory)
        context.defer(lambda: remove(self.directory))
        with open(os.path.join(self.directory, "index.php"), "w") as handle:
            handle.write(_php_source("before-reload"))
        self.port = free_port()
        # Rust: stdout null, stderr piped (the @pam-event lines are on stderr).
        self.stderr_path = temporary_path("dev-test-stderr.log")
        context.defer(lambda: remove(self.stderr_path))
        self.stderr = open(self.stderr_path, "wb")
        env = dict(os.environ)
        env.update({"PAM_TEST_PORT": str(self.port), "PAM_DEV_EVENTS": "1", "NO_COLOR": "1", "PAM_COLOR": "never"})
        self.popen = subprocess.Popen(
            [lib.BIN, "dev", "index.php"],
            cwd=self.directory,
            env=env,
            stdin=subprocess.DEVNULL,
            stdout=subprocess.DEVNULL,
            stderr=self.stderr,
            start_new_session=True,
        )
        self.pid = self.popen.pid
        context.defer(self.cleanup)

    def overwrite_script(self, version):
        with open(os.path.join(self.directory, "index.php"), "w") as handle:
            handle.write(_php_source(version))

    def wait_for_response(self, expected):
        deadline = time.monotonic() + 8
        while time.monotonic() < deadline:
            try:
                if expected in _http_get(self.port):
                    return
            except OSError:
                pass
            status = self.popen.poll()
            if status is not None:
                raise AssertionError("Pam dev stopped unexpectedly with %s: %s" % (status, self.stderr_text()[-1500:]))
            time.sleep(0.04)
        raise AssertionError("Pam dev did not serve response containing %r: %s" % (expected, self.stderr_text()[-1500:]))

    def stop(self):
        if self.popen.poll() is not None:
            return
        os.kill(self.pid, signal.SIGINT)  # the exact PID of the supervisor started above
        try:
            self.popen.wait(5)
        except subprocess.TimeoutExpired:
            raise AssertionError("Pam dev did not stop after SIGINT")

    def stderr_text(self):
        self.stderr.flush()
        with open(self.stderr_path, "rb") as handle:
            return handle.read().decode("utf-8", "replace")

    def events(self):
        events = []
        for line in self.stderr_text().splitlines():
            if line.startswith("@pam-event "):
                events.append(json.loads(line[len("@pam-event "):]))
        return events

    def cleanup(self):
        if self.popen.poll() is None:
            try:
                os.kill(self.pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
            self.popen.wait(5)
        # The child server of the supervisor lives in the session created for it.
        try:
            os.killpg(self.pid, signal.SIGKILL)
        except (ProcessLookupError, PermissionError):
            pass
        self.stderr.close()


@test
def reloads_the_php_process_after_a_file_change(context):
    dev = DevProcess(context)
    dev.wait_for_response("before-reload")

    dev.overwrite_script("after-reload")
    dev.wait_for_response("after-reload")

    dev.stop()
    events = dev.events()
    codes = [event.get("eventCode") for event in events]
    eq(codes, [1, 2, 3, 4, 5, 8], "PAM_DEV_EVENTS eventCode sequence (stderr: %s)" % dev.stderr_text()[-1500:])
    ensure(all(event.get("schemaVersion") == 1 for event in events), "schemaVersion: %s" % events)
    ensure(all(event.get("surfaceCode") == 1 for event in events), "surfaceCode: %s" % events)
    ensure(
        all(events[index]["sequence"] < events[index + 1]["sequence"] for index in range(len(events) - 1)),
        "sequence must increase: %s" % events,
    )
