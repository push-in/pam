#!/usr/bin/env python3
"""Black-box Laravel contract for the `pam` binary (port of tests/laravel.rs).

Usage:
    PAM_BIN=/path/to/pam python3 tests/laravel/run.py [scenario ...]

Requires `$PAM_BIN composer install --working-dir=compat/laravel-smoke
--no-interaction --prefer-dist` first. PAM_LARAVEL_COMPAT_ROOT overrides the
Laravel app root. Only throwaway SQLite files (or :memory:) in temp dirs are
used; inherited DB_*/REDIS_* variables are dropped so no real database can be
reached. PAM_LARAVEL_DATABASE_URLS opts into throwaway server databases as
well: space-separated Laravel database URLs whose scheme names the connection
(`mysql://root:pam@127.0.0.1:3306/pam pgsql://pam:pam@127.0.0.1:5432/pam`), on
a loopback address or a Unix socket only. The scenarios that run on them start
with `migrate:fresh`, which drops every table. Servers bind 127.0.0.1 on free
ports and are stopped by exact PID.
Prints one PASS/FAIL line per scenario; exits 1 on any failure.
"""

import http.client
import ipaddress
import json
import os
import shutil
import signal
import socket
import subprocess
import sys
import tempfile
import threading
import time
import urllib.parse
from pathlib import Path

APP_KEY = "base64:MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY="
REPO = Path(__file__).resolve().parents[2]
ARTISAN_TIMEOUT = 300
SCRUBBED_PREFIXES = ("DB_", "REDIS_", "DATABASE_", "MYSQL_", "PG", "MEMCACHED_")


def pam_bin():
    value = os.environ.get("PAM_BIN")
    if not value:
        sys.exit("PAM_BIN must point at the pam binary")
    return value


def laravel_root():
    value = os.environ.get("PAM_LARAVEL_COMPAT_ROOT")
    return Path(value) if value else REPO / "compat/laravel-smoke"


def base_env():
    return {
        key: value
        for key, value in os.environ.items()
        if not key.startswith(SCRUBBED_PREFIXES)
    }


def laravel_env(database, observers):
    env = base_env()
    env.update(
        {
            "APP_NAME": "Pam Laravel Compatibility",
            "APP_ENV": "testing",
            "APP_DEBUG": "false",
            "APP_KEY": APP_KEY,
            "APP_URL": "http://127.0.0.1",
            "LOG_CHANNEL": "stderr",
            "CACHE_STORE": "array",
            "SESSION_DRIVER": "array",
            "DB_CONNECTION": "sqlite",
            "DB_DATABASE": str(database),
            "QUEUE_CONNECTION": "database",
            "FILESYSTEM_DISK": "local",
            "SCOUT_DRIVER": "collection",
            "TELESCOPE_ENABLED": "true" if observers else "false",
            "PULSE_ENABLED": "true" if observers else "false",
        }
    )
    if "://" in str(database):
        del env["DB_DATABASE"]
        env["DB_CONNECTION"] = urllib.parse.urlsplit(str(database)).scheme
        env["DB_URL"] = str(database)
    return env


def is_local_server(host):
    if host == "localhost" or host.startswith("/"):
        return True
    try:
        return ipaddress.ip_address(host).is_loopback
    except ValueError:
        return False


def database_urls():
    # The scenarios drop every table of these databases, so only a server on
    # this machine is accepted: a loopback address or a Unix socket path.
    urls = os.environ.get("PAM_LARAVEL_DATABASE_URLS", "").split()
    for url in urls:
        host = urllib.parse.unquote(urllib.parse.urlsplit(url).hostname or "")
        if not is_local_server(host):
            sys.exit(f"PAM_LARAVEL_DATABASE_URLS accepts only loopback or Unix socket servers, not {host or url}")
    return urls


def run_artisan(root, database, arguments):
    return subprocess.run(
        [pam_bin(), "artisan", *arguments],
        cwd=root,
        env=laravel_env(database, False),
        stdin=subprocess.DEVNULL,
        capture_output=True,
        timeout=ARTISAN_TIMEOUT,
    )


def out(output):
    return "stdout={} stderr={}".format(
        output.stdout.decode(errors="replace"), output.stderr.decode(errors="replace")
    )


def check(condition, message=""):
    if not condition:
        text = str(message)
        if len(text) > 4000:
            text = text[:4000] + "...[truncated]"
        raise AssertionError(text)


def request(port, method, path, body="", headers=()):
    data = body.encode()
    with socket.create_connection(("127.0.0.1", port), timeout=5) as stream:
        stream.settimeout(5)
        head = (
            f"{method} {path} HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n"
            f"Content-Length: {len(data)}\r\n"
        )
        for name, value in headers:
            head += f"{name}: {value}\r\n"
        stream.sendall(head.encode() + b"\r\n" + data)
        chunks = []
        while True:
            chunk = stream.recv(65536)
            if not chunk:
                break
            chunks.append(chunk)
    return b"".join(chunks).decode("utf-8")


def response_body(response):
    head, separator, body = response.partition("\r\n\r\n")
    check(separator, "HTTP response must contain a header boundary")
    return body


def response_cookies(response):
    cookies = []
    for line in response.splitlines():
        name, separator, value = line.partition(":")
        if separator and name.lower() == "set-cookie":
            cookies.append(value.strip().split(";")[0])
    return cookies


def request_without_host(port, path):
    # HTTP/1.0 lets a client (a load balancer's health check) omit Host.
    with socket.create_connection(("127.0.0.1", port), timeout=5) as stream:
        stream.settimeout(5)
        stream.sendall(f"GET {path} HTTP/1.0\r\n\r\n".encode())
        chunks = []
        while True:
            chunk = stream.recv(65536)
            if not chunk:
                break
            chunks.append(chunk)
    return b"".join(chunks).decode("utf-8")


def has_livewire_script(body):
    # Livewire injects its script tag into a page with a component (minified
    # unless APP_DEBUG is on).
    return "/livewire.min.js" in body or "/livewire.js" in body


def resident_bytes(pid):
    with open(f"/proc/{pid}/status") as status:
        for line in status:
            if line.startswith("VmRSS:"):
                return int(line.split()[1]) * 1024
    raise AssertionError("VmRSS should be present")


def free_port():
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", 0))
        return probe.getsockname()[1]


class LaravelProcess:
    def __init__(
        self, max_response_bytes=None, observers=False, session_driver=None, extra_env=None, database=None
    ):
        root = laravel_root()
        check(
            (root / "vendor/autoload.php").is_file(),
            "install compat/laravel-smoke dependencies before running the Laravel contract",
        )
        optional_packages = (root / "vendor/laravel/socialite").is_dir() or (
            root / "vendor/laravel/horizon"
        ).is_dir()
        self.port = free_port()
        self.storage = Path(tempfile.mkdtemp(prefix=f"pam-laravel-storage-{os.getpid()}-{self.port}-"))
        self.log = Path(tempfile.mkstemp(prefix="pam-laravel-stderr-", suffix=".log")[1])
        self.child = None
        try:
            # database: None (SQLite in memory, unless the observers or the
            # session need tables), True (a migrated SQLite file), or a URL of
            # PAM_LARAVEL_DATABASE_URLS.
            if database is None and (observers or session_driver == "database"):
                database = True
            self.database = self.storage / "pam.sqlite" if database is True else database
            if self.database is not None:
                if database is True:
                    self.database.touch()
                    migrations = [["migrate", "--force", "--no-interaction"]]
                else:
                    migrations = [["migrate:fresh", "--force", "--no-interaction"]]
                if observers:
                    migrations += [
                        ["migrate", "--path=vendor/laravel/telescope/database/migrations", "--force", "--no-interaction"],
                        ["migrate", "--path=vendor/laravel/pulse/database/migrations", "--force", "--no-interaction"],
                    ]
                for arguments in migrations:
                    migration = run_artisan(root, self.database, arguments)
                    check(migration.returncode == 0, out(migration))
            env = laravel_env(self.database if self.database is not None else ":memory:", observers)
            if session_driver is not None:
                env["SESSION_DRIVER"] = session_driver
            env.update(extra_env or {})
            env["PAM_LARAVEL_SMOKE_PORT"] = str(self.port)
            env["PAM_LARAVEL_STORAGE_PATH"] = str(self.storage)
            if optional_packages:
                env["APP_DEBUG"] = "true"
            if max_response_bytes is not None:
                env["PAM_LARAVEL_MAX_RESPONSE_BYTES"] = str(max_response_bytes)
            with open(self.log, "wb") as log:
                self.child = subprocess.Popen(
                    [pam_bin(), "pam.php"],
                    cwd=root,
                    env=env,
                    stdin=subprocess.DEVNULL,
                    stdout=subprocess.DEVNULL,
                    stderr=log,
                )
            self.wait_until_ready()
        except BaseException:
            self.close()
            raise

    def stderr_tail(self):
        try:
            return self.log.read_bytes()[-3000:].decode(errors="replace")
        except OSError:
            return ""

    def wait_until_ready(self):
        deadline = time.monotonic() + 15
        while time.monotonic() < deadline:
            try:
                if '{"message":"pong"}' in request(self.port, "GET", "/api/ping"):
                    return
            except (OSError, UnicodeDecodeError):
                pass
            status = self.child.poll()
            if status is not None:
                raise AssertionError(f"Laravel on Pam exited during boot with {status}: {self.stderr_tail()}")
            time.sleep(0.04)
        raise AssertionError(f"Laravel on Pam did not become ready: {self.stderr_tail()}")

    def stop(self):
        if self.child is None or self.child.poll() is not None:
            return
        os.kill(self.child.pid, signal.SIGINT)  # exact PID we spawned
        try:
            self.child.wait(timeout=5)
        except subprocess.TimeoutExpired:
            self.child.kill()
            self.child.wait(timeout=5)

    def close(self):
        self.stop()
        shutil.rmtree(self.storage, ignore_errors=True)
        try:
            self.log.unlink()
        except OSError:
            pass

    def __enter__(self):
        return self

    def __exit__(self, kind, value, traceback):
        if kind is not None and not isinstance(value, KeyboardInterrupt):
            tail = self.stderr_tail()
            if tail and value is not None and value.args:
                value.args = (f"{value.args[0]}\n--- pam stderr tail ---\n{tail}",) + value.args[1:]
        self.close()
        return False


# --------------------------------------------------------------------------
# Scenarios
# --------------------------------------------------------------------------


def runs_artisan_with_real_cli_identity_and_arguments():
    root = laravel_root()
    output = run_artisan(root, ":memory:", ["--version"])
    check(output.returncode == 0, out(output))
    check("Laravel Framework" in output.stdout.decode(errors="replace"), out(output))

    runtime = run_artisan(root, ":memory:", ["pam:runtime", "argument-compatible"])
    check(runtime.returncode == 0, out(runtime))
    contract = json.loads(runtime.stdout.strip())
    check(contract["sapi"] == "cli", contract)
    check(contract["console"] is True, contract)
    check(contract["value"] == "argument-compatible", contract)
    check(contract["binary"] == "pam", contract)
    check(contract["stdin"] is True, contract)
    check(contract["stdout"] is True, contract)
    check(contract["stderr"] is True, contract)

    routes = run_artisan(root, ":memory:", ["route:list", "--path=api", "--except-vendor"])
    check(routes.returncode == 0, out(routes))
    check("api/ping" in routes.stdout.decode(errors="replace"), out(routes))

    commands_output = run_artisan(root, ":memory:", ["list", "--raw"])
    check(commands_output.returncode == 0, out(commands_output))
    commands = commands_output.stdout.decode(errors="replace")
    for command in (
        "livewire:publish",
        "pulse:check",
        "reverb:start",
        "sanctum:prune-expired",
        "scout:flush",
        "telescope:prune",
    ):
        check(command in commands, f"missing {command}: {commands}")
    if (root / "vendor/laravel/horizon").is_dir():
        check("horizon" in commands, f"missing horizon: {commands}")

    schedule = run_artisan(root, ":memory:", ["schedule:list"])
    check(schedule.returncode == 0, out(schedule))
    check("pam:schedule-probe" in schedule.stdout.decode(errors="replace"), out(schedule))


def runs_migrations_and_a_real_database_queue_through_artisan():
    root = laravel_root()
    directory = tempfile.mkdtemp(prefix="pam-laravel-artisan-")
    try:
        database = Path(directory) / f"pam-laravel-artisan-{os.getpid()}-contract.sqlite"
        database.touch()

        migration = run_artisan(root, database, ["migrate", "--force", "--no-interaction"])
        check(migration.returncode == 0, out(migration))

        status = run_artisan(root, database, ["migrate:status", "--no-interaction"])
        check(status.returncode == 0, out(status))
        check("create_pam_compatibility_tables" in status.stdout.decode(errors="replace"), out(status))

        seeded = run_artisan(root, database, ["pam:queue-seed", "queue-compatible"])
        check(seeded.returncode == 0, out(seeded))

        worked = run_artisan(
            root, database, ["queue:work", "database", "--once", "--no-interaction", "--tries=1"]
        )
        check(worked.returncode == 0, out(worked))

        result = run_artisan(root, database, ["pam:queue-result"])
        check(result.returncode == 0, out(result))
        check("queue-compatible" in result.stdout.decode(errors="replace"), out(result))
    finally:
        shutil.rmtree(directory, ignore_errors=True)


def rejects_unsafe_laravel_intra_worker_concurrency():
    env = base_env()
    env["PAM_LARAVEL_SMOKE_PORT"] = str(free_port())
    env["PAM_LARAVEL_MAX_CONCURRENT_REQUESTS"] = "2"
    try:
        output = subprocess.run(
            [pam_bin(), "pam.php"],
            cwd=laravel_root(),
            env=env,
            stdin=subprocess.DEVNULL,
            capture_output=True,
            timeout=30,
        )
    except subprocess.TimeoutExpired as error:
        raise AssertionError(
            "unsafe Laravel configuration was not rejected (still running after 30s): "
            + (error.stderr or b"").decode(errors="replace")
        )
    check(output.returncode != 0, out(output))
    stderr = output.stderr.decode(errors="replace")
    check("Laravel requires maxConcurrentRequests=1 per worker" in stderr, stderr)


def supports_laravel_database_cache_auth_validation_files_and_web_state():
    with LaravelProcess() as pam:
        port = pam.port
        packages = request(port, "GET", "/api/packages")
        check(packages.startswith("HTTP/1.1 200"), packages)
        for package in ("inertia", "livewire", "pulse", "reverb", "sanctum", "scout", "telescope"):
            check(f'"{package}":true' in packages, packages)
        for optional in ("horizon", "socialite"):
            if (laravel_root() / f"vendor/laravel/{optional}").is_dir():
                check(f'"{optional}":true' in packages, packages)
        if '"socialite":true' in packages:
            socialite = request(port, "GET", "/api/socialite-redirect")
            check(socialite.startswith("HTTP/1.1 200"), socialite)
            redirect = json.loads(response_body(socialite)).get("redirect")
            check(isinstance(redirect, str) and "github.com/login/oauth/authorize" in redirect, socialite)

        storage = request(port, "GET", "/api/storage-path")
        check(storage.startswith("HTTP/1.1 200"), storage)
        check("pam-laravel-storage-" in storage, f"custom storage path was not applied: {storage}")

        token_response = request(port, "POST", "/api/sanctum/token", "", [("accept", "application/json")])
        check(token_response.startswith("HTTP/1.1 200"), token_response)
        token = json.loads(response_body(token_response))["token"]
        check(isinstance(token, str), token_response)
        authorization = f"Bearer {token}"
        sanctum_user = request(
            port, "GET", "/api/sanctum/user", "",
            [("accept", "application/json"), ("authorization", authorization)],
        )
        check(sanctum_user.startswith("HTTP/1.1 200"), sanctum_user)
        check('"email":"pam@example.test"' in sanctum_user, sanctum_user)
        sanctum_anonymous = request(port, "GET", "/api/sanctum/user", "", [("accept", "application/json")])
        check(sanctum_anonymous.startswith("HTTP/1.1 401"), sanctum_anonymous)

        scout = request(port, "GET", "/api/scout/PAM")
        check(scout.startswith("HTTP/1.1 200"), scout)
        check('"pam@example.test"' in scout, scout)

        inertia = request(port, "GET", "/inertia-contract")
        check(inertia.startswith("HTTP/1.1 200"), inertia)
        check("inertia-compatible" in inertia, inertia)
        check("data-page=" in inertia, inertia)

        livewire = request(port, "GET", "/livewire-contract")
        check(livewire.startswith("HTTP/1.1 200"), livewire)
        check("livewire-compatible:0" in livewire, livewire)
        check("wire:snapshot" in livewire, livewire)

        authenticated = request(port, "GET", "/api/auth", "", [("authorization", "Bearer pam-secret")])
        check('{"authenticated":true,"id":42}' in authenticated, authenticated)
        anonymous = request(port, "GET", "/api/auth")
        check('{"authenticated":false,"id":null}' in anonymous, anonymous)

        json_headers = [("content-type", "application/json"), ("accept", "application/json")]
        valid = request(port, "POST", "/api/validate", '{"email":"pam@example.test","count":2}', json_headers)
        check(valid.startswith("HTTP/1.1 200"), valid)
        check('"email":"pam@example.test"' in valid, valid)
        invalid = request(port, "POST", "/api/validate", '{"email":"invalid","count":0}', json_headers)
        check(invalid.startswith("HTTP/1.1 422"), invalid)

        cached = request(port, "PUT", "/api/cache/persistent")
        check('{"value":"persistent"}' in cached, cached)
        cached_next = request(port, "GET", "/api/cache")
        check('{"value":"persistent"}' in cached_next, cached_next)

        first_row = request(port, "POST", "/api/database/first")
        check('{"count":1,"latest":"first"}' in first_row, first_row)
        second_row = request(port, "POST", "/api/database/second")
        check('{"count":2,"latest":"second"}' in second_row, second_row)

        job = request(port, "POST", "/api/sync-job/dispatched")
        check('{"value":"dispatched"}' in job, job)

        for value in ("first-context", "second-context"):
            injected = request(port, "GET", f"/api/container-injection/{value}")
            check(f'{{"event":"{value}","bus":"{value}"}}' in injected, injected)

        changed_locale = request(port, "GET", "/api/locale/pt_BR")
        check('{"application":"pt_BR","translator":"pt_BR"}' in changed_locale, changed_locale)
        default_locale = request(port, "GET", "/api/locale")
        check(
            '{"application":"en","translator":"en"}' in default_locale,
            f"request locale leaked into the next request: {default_locale}",
        )

        filesystem = request(port, "PUT", "/api/filesystem/storage-compatible")
        check('{"contents":"storage-compatible"}' in filesystem, filesystem)

        boundary = "pam-laravel-boundary"
        upload_body = (
            f"--{boundary}\r\nContent-Disposition: form-data; name=\"description\"\r\n\r\ncontract\r\n"
            f"--{boundary}\r\nContent-Disposition: form-data; name=\"document\"; filename=\"proof.txt\"\r\n"
            f"Content-Type: text/plain\r\n\r\nuploaded-content\r\n--{boundary}--\r\n"
        )
        uploaded = request(
            port, "POST", "/api/upload", upload_body,
            [("content-type", f"multipart/form-data; boundary={boundary}"), ("accept", "application/json")],
        )
        check(uploaded.startswith("HTTP/1.1 200"), uploaded)
        check('"description":"contract"' in uploaded, uploaded)
        check('"name":"proof.txt"' in uploaded, uploaded)
        check('"contents":"uploaded-content"' in uploaded, uploaded)

        first_session = request(port, "GET", "/session")
        check('{"count":1}' in first_session, first_session)
        session_cookies = [c for c in response_cookies(first_session) if "_session=" in c.lower()]
        check(session_cookies, f"Laravel should issue a session cookie: {first_session}")
        session_cookie = session_cookies[0]
        second_session = request(port, "GET", "/session", "", [("cookie", session_cookie)])
        check('{"count":2}' in second_session, second_session)
        isolated_session = request(port, "GET", "/session")
        check('{"count":1}' in isolated_session, isolated_session)

        csrf = request(port, "GET", "/csrf", "", [("cookie", session_cookie)])
        csrf_token = json.loads(response_body(csrf))["token"]
        check(isinstance(csrf_token, str), csrf)
        accepted = request(port, "POST", "/csrf", "", [("cookie", session_cookie), ("x-csrf-token", csrf_token)])
        check(accepted.startswith("HTTP/1.1 200"), accepted)
        check('{"accepted":true}' in accepted, accepted)
        rejected = request(port, "POST", "/csrf")
        check(rejected.startswith("HTTP/1.1 419"), rejected)

        cookie = request(port, "GET", "/cookie")
        check(cookie.startswith("HTTP/1.1 200"), cookie)
        check(any(value.startswith("pam_laravel=") for value in response_cookies(cookie)), cookie)

        pam.stop()


def records_real_requests_with_telescope_and_pulse_enabled():
    with LaravelProcess(observers=True) as pam:
        for request_number in range(8):
            value = f"observer-{request_number}"
            cached = request(pam.port, "PUT", f"/api/cache/{value}")
            check(cached.startswith("HTTP/1.1 200"), cached)
            database = request(pam.port, "POST", f"/api/database/{value}")
            check(database.startswith("HTTP/1.1 200"), database)

        pam.stop()
        check(pam.database is not None, "observer contract should use a persistent SQLite database")
        observed = run_artisan(laravel_root(), pam.database, ["pam:observer-counts"])
        check(observed.returncode == 0, out(observed))
        counts = json.loads(observed.stdout.strip())

        def positive(value):
            return isinstance(value, int) and not isinstance(value, bool) and value > 0

        check(positive(counts.get("telescope")), out(observed))
        check(positive(counts.get("pulse")), out(observed))


def package_lifecycle_request(port, request_number, authorization, session_cookie):
    kind = request_number % 4
    if kind == 0:
        return request(port, "GET", "/api/ping")
    if kind == 1:
        return request(port, "GET", "/livewire-contract", "", [("cookie", session_cookie)])
    if kind == 2:
        return request(port, "GET", "/inertia-contract", "", [("cookie", session_cookie)])
    return request(
        port, "GET", "/api/sanctum/user", "",
        [("accept", "application/json"), ("authorization", authorization)],
    )


def serves_laravel_with_isolated_requests_and_bounded_memory():
    with LaravelProcess() as pam:
        port = pam.port
        # response()->send() sends a raw `HTTP/1.1 200 OK` status line; the
        # end-of-request reset must not raise a warning (PHP 8.5) that
        # Laravel's error handler turns into a 500, for this request or the next.
        for _ in range(2):
            sent = request(port, "GET", "/api/send")
            check(sent.startswith("HTTP/1.1 200"), sent)
            check(response_body(sent).startswith("sent"), sent)
            nxt = request(port, "GET", "/api/ping")
            check('{"message":"pong"}' in nxt, nxt)

        response = request(
            port, "POST", "/api/echo", '{"value":"works"}',
            [("content-type", "application/json"), ("x-pam-test", "yes")],
        )
        check('{"value":"works","header":"yes"}' in response, response)

        state = request(port, "GET", "/api/state/secret")
        check('{"value":"secret"}' in state, state)
        nxt = request(port, "GET", "/api/state")
        check('{"leaked":false}' in nxt, nxt)

        suspended_result = {}

        def hold():
            try:
                suspended_result["response"] = request(port, "GET", "/api/hold/isolated")
            except BaseException as error:  # surfaced after join
                suspended_result["error"] = error

        suspended = threading.Thread(target=hold, daemon=True)
        suspended.start()
        time.sleep(0.075)
        # Laravel must never interleave inside a worker: a request that arrives
        # while another one is suspended waits for the slot and runs afterwards.
        queued_at = time.monotonic()
        queued = request(port, "GET", "/api/ping")
        check(queued.startswith("HTTP/1.1 200"), queued)
        check(
            time.monotonic() - queued_at >= 0.100,
            "the queued request ran while the suspended request held the worker",
        )
        suspended.join(timeout=15)
        check(not suspended.is_alive(), "suspended request did not finish")
        if "error" in suspended_result:
            raise suspended_result["error"]
        check('{"value":"isolated"}' in suspended_result["response"], suspended_result["response"])
        nxt = request(port, "GET", "/api/state")
        check('{"leaked":false}' in nxt, nxt)

        token_response = request(port, "POST", "/api/sanctum/token", "", [("accept", "application/json")])
        token = json.loads(response_body(token_response))["token"]
        check(isinstance(token, str), token_response)
        authorization = f"Bearer {token}"
        session = request(port, "GET", "/session")
        session_cookies = [c for c in response_cookies(session) if "_session=" in c.lower()]
        check(session_cookies, session)
        session_cookie = session_cookies[0]

        for request_number in range(256):
            response = package_lifecycle_request(port, request_number, authorization, session_cookie)
            check(response.startswith("HTTP/1.1 200"), response)
        baseline = resident_bytes(pam.child.pid)
        high_water = baseline
        for request_number in range(1, 2001):
            response = package_lifecycle_request(port, request_number, authorization, session_cookie)
            check(response.startswith("HTTP/1.1 200"), response)
            if request_number % 4 == 1:
                check("livewire-compatible:0" in response, response)
            if request_number % 250 == 0:
                high_water = max(high_water, resident_bytes(pam.child.pid))
        final_rss = resident_bytes(pam.child.pid)
        allowed_growth = 24 * 1024 * 1024
        print(
            f"  Laravel RSS: baseline={baseline // 1048576} MiB, high={high_water // 1048576} MiB, "
            f"final={final_rss // 1048576} MiB",
            file=sys.stderr,
        )
        check(
            max(final_rss - baseline, 0) <= allowed_growth,
            f"Laravel RSS grew from {baseline} to {final_rss} bytes (high water {high_water})",
        )
        pam.stop()


def isolates_state_set_through_the_application_object():
    # The App facade, app('app') and an injected Application resolve to the
    # request's sandbox, not to the root application every request is cloned
    # from: what one request binds there, or sets as its locale, is gone for
    # the next request (another client, no cookie).
    with LaravelProcess() as pam:
        port = pam.port
        stored = request(port, "GET", "/api/application-state/tenant-a")
        check(
            '{"facade":"tenant-a","binding":"tenant-a","injected":"tenant-a"}' in stored,
            stored,
        )
        nxt = request(port, "GET", "/api/application-state")
        check(
            '{"leaked":[],"sandbox":true}' in nxt,
            f"application state leaked into the next request: {nxt}",
        )

        changed = request(port, "GET", "/api/application-locale/pt_BR")
        check(
            '{"application":"pt_BR","translator":"pt_BR","carbon":"pt_BR"}' in changed,
            changed,
        )
        default = request(port, "GET", "/api/application-locale")
        check(
            '{"application":"en","translator":"en","carbon":"en"}' in default,
            f"App::setLocale() leaked into the next request: {default}",
        )
        pam.stop()


def resets_the_state_shared_services_keep_between_requests():
    # The session store, the cookie jar and Livewire are shared by every
    # request: the next request must not see the previous one's session id (a
    # route without the session middleware reads the store as the last request
    # left it) nor its queued cookies, and every page with a component gets
    # Livewire's assets, not only the first. A request without a Host header
    # still has a port.
    with LaravelProcess() as pam:
        port = pam.port
        web = request(port, "GET", "/session-id")
        check(web.startswith("HTTP/1.1 200"), web)
        web_id = json.loads(response_body(web))["id"]
        api = request(port, "GET", "/api/session-id")
        check(api.startswith("HTTP/1.1 200"), api)
        api_id = json.loads(response_body(api))["id"]
        check(
            isinstance(web_id, str) and isinstance(api_id, str) and api_id != web_id,
            f"the next request saw the previous request's session id: {web_id} {api_id}",
        )

        # Every request queues cookies on the jar the worker shares: a cookie a
        # request queued but did not send (the API group has no cookie
        # middleware) never reaches the next client.
        queued = request(port, "GET", "/api/queued-cookie/kept-in-the-jar")
        check('{"queued":true}' in queued, queued)
        nxt = request(port, "GET", "/session")
        check(nxt.startswith("HTTP/1.1 200"), nxt)
        check(
            not any(cookie.startswith("pam_queued=") for cookie in response_cookies(nxt)),
            f"the next client got a cookie the previous request queued: {nxt}",
        )

        # Without a Host header the port follows the scheme, as with one.
        hostless = request_without_host(port, "/api/port")
        check('"port":80' in response_body(hostless), hostless)

        for page in ("first", "second"):
            livewire = request(port, "GET", "/livewire-page")
            check("livewire-compatible:0" in livewire, livewire)
            check(
                has_livewire_script(response_body(livewire)),
                f"the {page} page with a component did not get Livewire's script: {livewire}",
            )
        pam.stop()


def persists_every_visitors_session():
    # Every request shares the session store and its handler. With
    # SESSION_DRIVER=database, the driver of Laravel 11 and later and of
    # `pam init --template laravel`, the handler took every new session for an
    # existing row once it had written one, so the UPDATE matched nothing. With
    # SESSION_DRIVER=cookie, it queued every session on the cookie jar of the
    # request that made it, which no later response sent. Either way no later
    # visitor kept a session (no login, a 419 on every form).
    failures = []
    for driver in ("database", "cookie", "file"):
        try:
            keeps_three_visitors_sessions_apart(driver)
        except AssertionError as error:
            failures.append(f"SESSION_DRIVER={driver}: {error}")
    check(not failures, "\n".join(failures))


def keeps_three_visitors_sessions_apart(driver):
    with LaravelProcess(session_driver=driver) as pam:
        port = pam.port
        cookies = {}
        names = {}
        for visitor in ("first", "second", "third"):
            started = request(port, "GET", "/session")
            check('{"count":1}' in started, started)
            cookies[visitor] = response_cookies(started)
            check(
                any("_session=" in cookie.lower() for cookie in cookies[visitor]),
                f"Laravel should issue a session cookie: {started}",
            )
            names[visitor] = {cookie.split("=", 1)[0] for cookie in cookies[visitor]}
        for visitor in ("first", "second", "third"):
            again = request(port, "GET", "/session", "", [("cookie", "; ".join(cookies[visitor]))])
            check('{"count":2}' in again, f"the {visitor} visitor's session was lost: {again}")
            names[visitor] |= {cookie.split("=", 1)[0] for cookie in response_cookies(again)}
        # The cookie driver names a session's cookie after its id: a response
        # must never carry another visitor's.
        common = {"XSRF-TOKEN"} | {name for name in set().union(*names.values()) if name.endswith("_session")}
        for visitor, own in names.items():
            for other, theirs in names.items():
                check(
                    other == visitor or not (own - common) & (theirs - common),
                    f"the {visitor} and {other} visitors got the same session cookie: {names}",
                )
        pam.stop()


def keeps_flashed_data_for_the_next_request():
    # redirect()->with() (and session()->flash()) keep a status message for the
    # next request of the same visitor only. A visitor who already had a
    # session (any page before the redirect) lost it: the next request never
    # saw it. Checked with every session driver and without pam-laravel's
    # state guard, as in `pam init --template laravel`.
    failures = []
    for driver in ("database", "file", "cookie"):
        try:
            with LaravelProcess(
                session_driver=driver,
                extra_env={"PAM_LARAVEL_STATE_GUARD": "false", "PAM_LARAVEL_OBSERVABILITY": "false"},
            ) as pam:
                port = pam.port
                jar = {}

                def visit(path):
                    response = request(port, "GET", path, "", [("cookie", "; ".join(f"{k}={v}" for k, v in jar.items()))])
                    for cookie in response_cookies(response):
                        name, _, value = cookie.partition("=")
                        jar[name] = value
                    return response

                visit("/flash/read")  # the visitor's session exists before the redirect
                redirected = visit("/flash/redirect")
                check(redirected.startswith("HTTP/1.1 302"), redirected)
                shown = visit("/flash/read")
                check('{"status":"saved"}' in shown, f"the flashed status was lost after the redirect: {shown}")
                again = visit("/flash/read")
                check('{"status":null}' in again, f"the flashed status outlived the next request: {again}")
                pam.stop()
        except AssertionError as error:
            failures.append(f"SESSION_DRIVER={driver}: {error}")
    check(not failures, "\n".join(failures))


INERTIA_HEADERS = [("x-inertia", "true"), ("x-requested-with", "XMLHttpRequest")]


def visit_with(port, jar, path, headers=()):
    cookies = [("cookie", "; ".join(f"{k}={v}" for k, v in jar.items()))] if jar else []
    response = request(port, "GET", path, "", [*cookies, *headers])
    for cookie in response_cookies(response):
        name, _, value = cookie.partition("=")
        jar[name] = value
    return response


def inertia_page(port, jar, path, who):
    response = visit_with(port, jar, path, INERTIA_HEADERS)
    check(response.startswith("HTTP/1.1 200"), f"{who}: {response}")
    return json.loads(response_body(response))


def keeps_inertia_shared_props_to_their_own_request():
    # A service provider shares `app` at boot, which makes Inertia's response
    # factory on the root application, and the page's middleware shares
    # `flash` only with a visitor who has one. Every request used that one
    # factory, so the next visitor, with no session, got the previous
    # visitor's flash (push-in/pam-team#250). The prop shared at boot stays.
    with LaravelProcess(
        extra_env={"PAM_LARAVEL_STATE_GUARD": "false", "PAM_LARAVEL_OBSERVABILITY": "false"},
    ) as pam:
        port = pam.port
        alice = {}
        redirected = visit_with(port, alice, "/inertia/flash")
        check(redirected.startswith("HTTP/1.1 302"), redirected)
        shown = inertia_page(port, alice, "/inertia/page", "alice's page")["props"]
        check(
            shown.get("flash") == "saved-by-alice" and shown.get("app") == "pam-laravel-compatibility",
            f"alice's page lacks her flash or the prop shared at boot: {shown}",
        )
        for visitor in ("bob", "carol"):
            other = inertia_page(port, {}, "/inertia/page", f"{visitor}'s page")["props"]
            check("flash" not in other, f"{visitor} got the previous visitor's flash: {other}")
            check(other.get("app") == "pam-laravel-compatibility", f"{visitor} lost the prop shared at boot: {other}")
        pam.stop()


def resets_the_inertia_state_the_boot_made():
    # What a request changes on Inertia's objects made at boot stayed for the
    # next visitors (push-in/pam-team#250): an Inertia::scroll() shared at boot
    # rendered the first visitor's data to everyone, with one more mergeProps
    # entry per page, and so did one wrapped in an Inertia::always(); a toast shared through the factory a boot service holds
    # reached the next visitors; and the SSR gateway's exclusions grew by a
    # middleware's $withoutSsr on every request.
    with LaravelProcess(
        extra_env={"PAM_LARAVEL_STATE_GUARD": "false", "PAM_LARAVEL_OBSERVABILITY": "false"},
    ) as pam:
        port = pam.port
        alice = {}
        visit_with(port, alice, "/inertia/flash")
        page = inertia_page(port, alice, "/inertia/page", "alice's page")
        check(page["props"]["inbox"]["data"] == ["saved-by-alice"], f"alice's inbox: {page['props']}")
        check(page["props"]["wrapped"]["data"] == ["saved-by-alice"], f"alice's wrapped scroll: {page['props']}")
        merges = page.get("mergeProps")
        for visitor in ("bob", "carol"):
            other = inertia_page(port, {}, "/inertia/page", f"{visitor}'s page")
            check(
                other["props"]["inbox"]["data"] == ["nothing"],
                f"{visitor} got the first visitor's inbox: {other['props']['inbox']}",
            )
            check(
                other["props"]["wrapped"]["data"] == ["nothing"],
                f"{visitor} got the first visitor's wrapped scroll: {other['props']['wrapped']}",
            )
            check(other.get("mergeProps") == merges, f"{visitor}'s mergeProps grew: {other.get('mergeProps')}")

        toasted = inertia_page(port, {}, "/inertia/toast", "dave's page")["props"]
        check(toasted.get("toast") == "toast-for-dave", f"dave's own toast is missing: {toasted}")
        for visitor in ("erin", "frank"):
            other = inertia_page(port, {}, "/inertia/page", f"{visitor}'s page")["props"]
            check("toast" not in other, f"{visitor} got the previous visitor's toast: {other}")

        for attempt in range(3):
            response = request(port, "GET", "/inertia/without-ssr")
            check(response.startswith("HTTP/1.1 200"), response)
            excluded = json.loads(response_body(response))["excluded"]
            check(
                excluded == ["reports/*", "admin/*"],
                f"request {attempt + 1}: the SSR exclusions kept earlier requests' paths: {excluded}",
            )
        pam.stop()


def delivers_after_commit_events_only_after_the_commit():
    # A database connection keeps the transaction manager it was made with.
    # When a request opens it (pam-laravel's query listener opens it at boot,
    # so it stays off here, as in an app without pam-laravel), after-commit
    # events of every later request must wait on that manager too, or they
    # reach their listeners inside the transaction, even one that rolls back.
    with LaravelProcess(extra_env={"PAM_LARAVEL_OBSERVABILITY": "false"}) as pam:
        for attempt in ("first", "second", "third"):
            response = request(pam.port, "GET", "/api/after-commit")
            check(
                '{"delivered":["committed@0"]}' in response,
                f"the {attempt} request delivered an after-commit event early: {response}",
            )
        pam.stop()


def rolls_back_the_transactions_a_request_leaves_open():
    # Every request of the worker shares the database connection. A
    # transaction a request leaves open (it returned before its commit, or
    # failed after beginTransaction()) held the next requests, from any
    # client: they read its uncommitted rows, and their own commits were
    # savepoints, lost when the worker stopped. pam-laravel's state guard
    # rolls them back, so it stays off here, as in an app without pam-laravel.
    # Runs on SQLite and on every database of PAM_LARAVEL_DATABASE_URLS.
    failures = []
    for database in (True, *database_urls()):
        try:
            leaves_transactions_open_then_commits(database)
        except AssertionError as error:
            name = "sqlite" if database is True else urllib.parse.urlsplit(database).scheme
            failures.append(f"{name}: {error}")
    check(not failures, "\n".join(failures))


def leaves_transactions_open_then_commits(database):
    connection = "sqlite" if database is True else urllib.parse.urlsplit(database).scheme
    with LaravelProcess(database=database, extra_env={"PAM_LARAVEL_STATE_GUARD": "false"}) as pam:
        port = pam.port
        # The last one loses the connection, so the rollback fails too: the
        # bridge disconnects, and the next request connects again.
        for transaction, status in (("left-open", 200), ("failed", 500), ("lost", 200)):
            left = request(port, "POST", f"/api/transaction/{transaction}")
            check(left.startswith(f"HTTP/1.1 {status}"), left)
            after = request(port, "GET", "/api/transaction")
            check(
                '{"level":0,"values":[]}' in after,
                f"the request after the {transaction} transaction ran inside it: {after}",
            )
        committed = request(port, "POST", "/api/database/committed")
        check('"latest":"committed"' in committed, committed)
        items = run_artisan(laravel_root(), pam.database, ["pam:items"])
        check(items.returncode == 0, out(items))
        check(
            items.stdout.strip() == b'["committed"]',
            f"the commit did not reach the database: {out(items)}",
        )
        pam.stop()
        warnings = [line for line in pam.log.read_text(errors="replace").splitlines() if "rolled back" in line]
        expected = f"pam laravel: rolled back 1 open transaction level(s) left by a request on connection {connection}"
        lost = f"{expected}; the rollback failed (PDOException), so the connection was closed"
        check(
            len(warnings) == 3
            and all(line.endswith(expected) for line in warnings[:2])
            and warnings[2].endswith(lost),
            f"one warning per transaction left open, with no SQL and no value: {warnings}",
        )


def cancel_request(port, path, after):
    # The client leaves while the handler waits: the worker cancels the request.
    with socket.create_connection(("127.0.0.1", port), timeout=5) as stream:
        stream.sendall(f"GET {path} HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n".encode())
        time.sleep(after)


def forgets_the_previous_visitor_whatever_a_request_leaves():
    # A request leaves its visitor's login (the guard), session and queued
    # cookies on services every request of the worker shares. The next
    # visitor, with no cookie, must get none of them, whatever the request
    # left: an open transaction, one whose after-rollback callback throws (the
    # rollback after the request fails, which skipped the reset), or a
    # cancelled request whose cleanup waits again. pam-laravel's state guard
    # and query listener stay off, as in an app without pam-laravel.
    with LaravelProcess(
        database=True,
        extra_env={"PAM_LARAVEL_STATE_GUARD": "false", "PAM_LARAVEL_OBSERVABILITY": "false"},
    ) as pam:
        port = pam.port
        for left in ("throwing-rollback", "transaction", "cancelled"):
            signed_in = None
            if left == "cancelled":
                cancel_request(port, f"/identity/sign-in/{left}", 0.5)
            else:
                signed_in = request(port, "GET", f"/identity/sign-in/{left}")
            nxt = request(port, "GET", "/identity")
            check(nxt.startswith("HTTP/1.1 200"), f"after {left}: {nxt}")
            check(
                '{"user":null,"owner":null}' in nxt,
                f"after a request that left {left}, the next visitor got its login or session: {nxt}",
            )
            check(
                not any(cookie.startswith("pam_remember=") for cookie in response_cookies(nxt)),
                f"after a request that left {left}, the next visitor got its queued cookie: {nxt}",
            )
            # The cleanup's failure is not the visitor's: the response stands.
            if signed_in is not None:
                check(signed_in.startswith("HTTP/1.1 200"), f"{left}: {signed_in}")
                check(
                    any(cookie.startswith("pam_remember=") for cookie in response_cookies(signed_in)),
                    f"{left}: the visitor who signed in should get the queued cookie: {signed_in}",
                )
        pam.stop()
        log = pam.log.read_text(errors="replace")
        warnings = [line for line in log.splitlines() if "rolled back" in line]
        expected = "pam laravel: rolled back 1 open transaction level(s) left by a request on connection sqlite"
        check(
            len(warnings) == 2
            and warnings[0].endswith(f"{expected}; the rollback failed (RuntimeException), so the connection was closed")
            and warnings[1].endswith(expected),
            f"one warning per transaction left open, naming a failed rollback: {warnings}",
        )
        # The application's exception handler (LOG_CHANNEL=stderr) reports it.
        check(
            "The after-rollback callback failed." in log,
            "the failed rollback should reach the application's exception handler",
        )
        # The cancelled request ran: it signed in and waited until its client left.
        check("was cancelled" in log, "the signed-in request should be cancelled while it waits")


def runs_no_php_for_the_requests_a_worker_holds_after_an_exit():
    # A request that leaves through exit() (die, dd(), a fatal error) skips
    # every finally: the bridge never releases it, so the view factory keeps
    # its template sections and the shared connection its open transaction.
    # The worker drains, but a request it already held on a keep-alive
    # connection ran on that engine: the next client got the previous
    # client's page, or ran inside its transaction and lost its own writes
    # after a 200 (push-in/pam-team#361). It gets 503 with Retry-After
    # instead, and retries on a fresh worker.
    failures = []
    for case in (
        ("a page whose layout exits", "GET", "/bailout/page/alice?exit=1", "/bailout/page/bob",
         ("ALICE-PRIVATE-BALANCE-1234", "page of alice")),
        ("an exit inside a transaction", "POST", "/api/transaction/exit", "/api/transaction",
         ('"level":1', "exited")),
    ):
        try:
            exits_then_serves_a_held_request(*case)
        except AssertionError as error:
            failures.append(str(error))
    check(not failures, "\n".join(failures))


def exits_then_serves_a_held_request(name, method, path, next_path, leaks):
    with LaravelProcess(
        database=True,
        extra_env={"PAM_LARAVEL_STATE_GUARD": "false", "PAM_LARAVEL_OBSERVABILITY": "false"},
    ) as pam:
        # B: a keep-alive connection the worker holds, idle after one request.
        held = http.client.HTTPConnection("127.0.0.1", pam.port, timeout=5)
        held.connect()
        held.auto_open = 0  # the next request must go on this connection, or fail
        try:
            held.request("GET", "/api/ping")
            ping = held.getresponse()
            check(ping.status == 200, f"{name}: GET /api/ping on the held connection: {ping.status}")
            ping.read()
            # A: leaves the engine through exit().
            exited = request(pam.port, method, path).partition("\r\n")[0]
            try:
                held.request("GET", next_path)
                answer = held.getresponse()
                retry_after = answer.getheader("retry-after")
                outcome = f"HTTP/1.1 {answer.status}\n{answer.read().decode(errors='replace')}"
            except (OSError, http.client.HTTPException) as error:
                retry_after = None
                outcome = f"transport error: {error!r}"
            check(
                not any(leak in outcome for leak in leaks),
                f"{name} (A: {exited}): B's request ran on the engine A's exit left: {outcome[:600]}",
            )
            check(
                outcome.startswith("HTTP/1.1 503") and retry_after == "1",
                f"{name} (A: {exited}): B's request after A's exit: {outcome[:600]} (retry-after {retry_after!r})",
            )
        finally:
            held.close()
        pam.stop()
        # Nothing of A's transaction, nor anything B wrote in it, reached the database.
        items = run_artisan(laravel_root(), pam.database, ["pam:items"])
        check(items.returncode == 0, out(items))
        check(items.stdout.strip() == b"[]", f"{name}: rows after the exit: {out(items)}")


def never_runs_the_after_commit_work_of_an_abandoned_transaction():
    # The transaction manager every connection shares keeps the abandoned
    # transaction when its rollback fails: its after-commit work ran on the
    # next commit, in another client's request.
    with LaravelProcess(
        database=True,
        extra_env={"PAM_LARAVEL_STATE_GUARD": "false", "PAM_LARAVEL_OBSERVABILITY": "false"},
    ) as pam:
        port = pam.port
        abandoned = request(port, "POST", "/api/transaction/abandoned")
        for attempt in ("first", "second"):
            committed = request(port, "POST", "/api/transaction/committed-after-abandoned")
            check(
                '{"abandoned_after_commit":null}' in committed,
                f"the {attempt} commit after an abandoned transaction ran its after-commit work: {committed}",
            )
        check(abandoned.startswith("HTTP/1.1 200"), abandoned)
        pam.stop()


def keeps_query_listeners_to_their_own_request():
    # A connection kept the event dispatcher of the request that ended last, so
    # a query listener one request registered heard the next request's SQL and
    # bindings, whoever sent it.
    with LaravelProcess(
        database=True,
        extra_env={"PAM_LARAVEL_STATE_GUARD": "false", "PAM_LARAVEL_OBSERVABILITY": "false"},
    ) as pam:
        port = pam.port
        listening = request(port, "GET", "/api/query-listener/listen")
        check('{"listening":true}' in listening, listening)
        other = request(port, "GET", "/api/query-listener/query/another-visitors-secret")
        check('{"count":0}' in other, other)
        heard = request(port, "GET", "/api/query-listener/heard")
        check("heard-by-its-own-request" in heard, f"the listener should hear its own request: {heard}")
        check(
            "another-visitors-secret" not in heard,
            f"a query listener heard the next request's SQL and bindings: {heard}",
        )
        pam.stop()


def delivers_a_requests_own_events_to_its_listeners():
    # Database connections, cache repositories and log channels outlive the
    # request that made them, and kept the event dispatcher of that request or
    # of the root. From the second request of a worker on, the listeners a
    # request registered with Event::listen() heard none of its own queries,
    # cache events or log messages, and each kept a finished request's
    # dispatcher, with its container, alive.
    with LaravelProcess(
        database=True,
        extra_env={"PAM_LARAVEL_STATE_GUARD": "false", "PAM_LARAVEL_OBSERVABILITY": "false"},
    ) as pam:
        for attempt in range(1, 4):
            heard = request(pam.port, "GET", "/api/request-listeners")
            check(
                '{"query":1,"cache":1,"quiet_cache":0,"log":1,"previous_dispatcher_alive":false}' in heard,
                f"request {attempt} of the worker should hear its own events: {heard}",
            )
        pam.stop()


def keeps_one_connection_for_every_service_after_a_failed_rollback():
    # When the rollback after a request fails, the bridge closes the
    # connection. Services made before hold the connection object: the
    # database queue, the database session handler. Purged from the manager,
    # it stayed with them, outside it: it kept the event dispatcher of the
    # request that failed, whose query listener then heard every later
    # request's SQL and bindings (session ids and payloads, through the session
    # handler), and it opened a database session of its own, outside the
    # request's transaction: a job pushed in a transaction that rolled back
    # stayed queued (on SQLite, a write before the push waited on the
    # request's own lock until the request timed out).
    with LaravelProcess(
        database=True,
        extra_env={"PAM_LARAVEL_STATE_GUARD": "false", "PAM_LARAVEL_OBSERVABILITY": "false"},
    ) as pam:
        port = pam.port
        # The queue takes its connection before the rollback fails.
        warm = request(port, "POST", "/api/queue/push-and-roll-back/warm-up")
        check('{"jobs":0}' in warm, warm)
        left = request(port, "POST", "/api/query-listener/listen-and-abandon")
        check(left.startswith("HTTP/1.1 200"), left)
        pushed = request(port, "POST", "/api/queue/push-and-roll-back/another-visitors-secret")
        check(
            '{"jobs":0}' in pushed,
            f"after a failed rollback, a job pushed in a transaction that rolled back stayed queued: {pushed}",
        )
        heard = request(port, "GET", "/api/query-listener/heard")
        check(
            "another-visitors-secret" not in heard,
            f"after a failed rollback, that request's query listener heard a later request: {heard}",
        )
        pam.stop()
        warnings = [line for line in pam.log.read_text(errors="replace").splitlines() if "rolled back" in line]
        check(
            len(warnings) == 1 and warnings[0].endswith("so the connection was closed"),
            f"one warning, naming the failed rollback: {warnings}",
        )


def read_one_response(stream):
    """One HTTP/1.1 response from a keep-alive connection (Content-Length or chunked)."""
    data = b""
    while b"\r\n\r\n" not in data:
        chunk = stream.recv(65536)
        check(chunk, f"the connection closed before a response: {data!r}")
        data += chunk
    head, _, body = data.partition(b"\r\n\r\n")
    fields = {}
    for line in head.decode("latin-1").split("\r\n")[1:]:
        name, _, value = line.partition(":")
        fields[name.strip().lower()] = value.strip()
    if "content-length" in fields:
        length = int(fields["content-length"])
        while len(body) < length:
            chunk = stream.recv(65536)
            check(chunk, "the connection closed inside a response body")
            body += chunk
    else:
        while not body.endswith(b"0\r\n\r\n"):
            chunk = stream.recv(65536)
            check(chunk, "the connection closed inside a chunked body")
            body += chunk
    return head.decode("latin-1")


def read_to_end(stream):
    chunks = []
    while True:
        chunk = stream.recv(65536)
        if not chunk:
            break
        chunks.append(chunk)
    return b"".join(chunks).decode("utf-8", errors="replace")


def stops_a_timed_out_request_without_leaking_it_to_the_next():
    # requestTimeoutMs is 1000. Request A keeps the worker in a loop without
    # a call (which pam start's JIT compiles): after its page's sections went
    # into the shared view factory, or with its transaction open. Request B
    # comes meanwhile, on a keep-alive connection the worker already served.
    # The deadline interrupt throws Pam\Http\RequestTimedOut into A, and A
    # gets 504. The fatal error of max_execution_time skipped every finally:
    # B got Alice's page, and ran inside her transaction (push-in/pam-team#338).
    # A finally the exception runs can itself be cut short, so the worker runs
    # no more PHP after it: B gets 503 with Retry-After and retries on a fresh
    # worker (ADR 0019). Here pam runs one process, which the drain stops, so
    # the retry is not part of the scenario; nothing A wrote in its transaction
    # may reach the database. pam-laravel's guards stay off, as in an app
    # without it.
    env = {
        "PAM_LARAVEL_REQUEST_TIMEOUT_MS": "1000",
        "PAM_LARAVEL_STATE_GUARD": "false",
        "PAM_LARAVEL_OBSERVABILITY": "false",
    }
    cases = (
        ("GET", "/timeout/page/alice", "/timeout/page/bob", None, "ALICE"),
        ("POST", "/api/transaction/spinning", "/api/transaction", True, "spinning"),
    )
    for method, stuck, held, database, leaked in cases:
        with LaravelProcess(database=database, extra_env=env) as pam:
            keep_alive = socket.create_connection(("127.0.0.1", pam.port), timeout=10)
            stuck_client = socket.create_connection(("127.0.0.1", pam.port), timeout=10)
            try:
                keep_alive.sendall(b"GET /api/ping HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n")
                check(read_one_response(keep_alive).startswith("HTTP/1.1 200"), "the first keep-alive request")
                stuck_client.sendall(
                    f"{method} {stuck} HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 0\r\nConnection: close\r\n\r\n".encode()
                )
                time.sleep(0.3)
                keep_alive.sendall(f"GET {held} HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n".encode())
                held_answer = read_to_end(keep_alive)
                stuck_answer = read_to_end(stuck_client)
            finally:
                keep_alive.close()
                stuck_client.close()
            check(stuck_answer.startswith("HTTP/1.1 504"), f"{stuck}: {stuck_answer[:300]}")
            head, _, body = held_answer.partition("\r\n\r\n")
            status_line = head.partition("\r\n")[0]
            check(
                status_line.startswith("HTTP/1.1 503") and "\r\nretry-after: 1\r\n" in head.lower() + "\r\n"
                and leaked not in body,
                f"the request after {stuck} on the same worker: {head[:400]} {body[:400]}",
            )
            if database:
                pam.stop()
                items = run_artisan(laravel_root(), pam.database, ["pam:items"])
                check(items.returncode == 0, out(items))
                check(items.stdout.strip() == b"[]", f"rows after {stuck}: {out(items)}")


def streams_laravel_responses_progressively_and_preserves_binary_ranges():
    with LaravelProcess() as pam:
        with socket.create_connection(("127.0.0.1", pam.port), timeout=5) as stream:
            stream.settimeout(0.175)
            stream.sendall(b"GET /api/stream HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
            started = time.monotonic()
            progressive = b""
            while b"pam-stream-first|" not in progressive:
                try:
                    read = stream.recv(8 * 1024)
                except socket.timeout:
                    raise AssertionError(
                        f"read timed out (175ms) before the first chunk after "
                        f"{time.monotonic() - started:.3f}s: {progressive[:500]!r}"
                    )
                check(read, "stream ended before its first chunk")
                progressive += read
            check(
                time.monotonic() - started < 0.225,
                "Laravel buffered the streamed response instead of flushing its first chunk "
                f"({time.monotonic() - started:.3f}s)",
            )
            stream.settimeout(3)
            while True:
                read = stream.recv(65536)
                if not read:
                    break
                progressive += read
            check(b"|pam-stream-last" in progressive, "stream did not contain its final chunk")
            check(len(progressive) >= 128 * 1024, len(progressive))

        # PHP blocking between chunks (usleep) must not hold the first one back.
        with socket.create_connection(("127.0.0.1", pam.port), timeout=5) as stream:
            stream.settimeout(5)
            started = time.monotonic()
            stream.sendall(b"GET /api/stream-blocking HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
            blocking = b""
            first_chunk = None
            while True:
                read = stream.recv(8 * 1024)
                if not read:
                    break
                blocking += read
                if first_chunk is None and b"pam-blocking-first|" in blocking:
                    first_chunk = time.monotonic() - started
            complete = time.monotonic() - started
        check(first_chunk is not None, "the blocking stream never sent its first chunk")
        check(b"|pam-blocking-last" in blocking, blocking.decode(errors="replace"))
        check(complete >= 0.650, f"{complete:.3f}s")
        check(first_chunk < 0.400, f"first chunk after {first_chunk:.3f}s, complete after {complete:.3f}s")

        ranged = request(pam.port, "GET", "/api/download", "", [("range", "bytes=5-9")])
        check(ranged.startswith("HTTP/1.1 206"), ranged)
        check("content-range: bytes 5-9/37" in ranged.lower(), ranged)
        check(response_body(ranged).encode() == b"56789", ranged)

        head = request(pam.port, "HEAD", "/api/download")
        check(head.startswith("HTTP/1.1 200"), head)
        check("content-length: 37" in head.lower(), head)
        check(response_body(head) == "", head)
        pam.stop()


def cancels_disconnected_streams_and_enforces_response_limits():
    with LaravelProcess() as pam:
        stream = socket.create_connection(("127.0.0.1", pam.port), timeout=5)
        try:
            stream.settimeout(2)
            stream.sendall(b"GET /api/stream-unbounded HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n")
            check(len(stream.recv(8 * 1024)) > 0, "no data from the unbounded stream")
        finally:
            stream.close()

        deadline = time.monotonic() + 3
        while True:
            try:
                if request(pam.port, "GET", "/api/ping").startswith("HTTP/1.1 200"):
                    break
            except (OSError, UnicodeDecodeError):
                pass
            check(time.monotonic() < deadline, "a disconnected client retained the Laravel request slot")
            time.sleep(0.02)
        pam.stop()

    with LaravelProcess(max_response_bytes=128 * 1024) as limited:
        oversized = request(limited.port, "GET", "/api/oversized")
        check(oversized.startswith("HTTP/1.1 500"), oversized)
        check("x" * 1024 not in oversized, "oversized application data leaked into the error response")
        healthy = request(limited.port, "GET", "/api/ping")
        check(healthy.startswith("HTTP/1.1 200"), healthy)
        limited.stop()


def sends_numeric_header_names():
    # "123" is a valid header name, but Symfony's header bag returns it under
    # an int key, and the bridge answered 500 (TypeError from strtolower()).
    with LaravelProcess() as pam:
        response = request(pam.port, "GET", "/numeric-header")
        head = response.partition("\r\n\r\n")[0].lower()
        check(head.startswith("http/1.1 200"), f"expected 200: {response[:300]}\n{pam.stderr_tail()}")
        check("\r\n123: num" in head, f"the numeric header should reach the wire: {head}")
        check(response_body(response) == "numeric", response)
        pam.stop()


SCENARIOS = [
    runs_artisan_with_real_cli_identity_and_arguments,
    runs_migrations_and_a_real_database_queue_through_artisan,
    rejects_unsafe_laravel_intra_worker_concurrency,
    supports_laravel_database_cache_auth_validation_files_and_web_state,
    records_real_requests_with_telescope_and_pulse_enabled,
    serves_laravel_with_isolated_requests_and_bounded_memory,
    isolates_state_set_through_the_application_object,
    resets_the_state_shared_services_keep_between_requests,
    persists_every_visitors_session,
    keeps_flashed_data_for_the_next_request,
    keeps_inertia_shared_props_to_their_own_request,
    resets_the_inertia_state_the_boot_made,
    delivers_after_commit_events_only_after_the_commit,
    rolls_back_the_transactions_a_request_leaves_open,
    forgets_the_previous_visitor_whatever_a_request_leaves,
    runs_no_php_for_the_requests_a_worker_holds_after_an_exit,
    never_runs_the_after_commit_work_of_an_abandoned_transaction,
    keeps_query_listeners_to_their_own_request,
    delivers_a_requests_own_events_to_its_listeners,
    keeps_one_connection_for_every_service_after_a_failed_rollback,
    streams_laravel_responses_progressively_and_preserves_binary_ranges,
    cancels_disconnected_streams_and_enforces_response_limits,
    stops_a_timed_out_request_without_leaking_it_to_the_next,
    sends_numeric_header_names,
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
            message = f"{type(error).__name__}: {error}"
            print(f"FAIL {scenario.__name__} ({time.monotonic() - started:.1f}s)\n  {message}", flush=True)
        else:
            print(f"PASS {scenario.__name__} ({time.monotonic() - started:.1f}s)", flush=True)
    sys.exit(1 if failures else 0)


if __name__ == "__main__":
    main()
