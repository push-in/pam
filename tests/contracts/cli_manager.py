"""Ports of tests/cli.rs: process manager, deploy, release traffic and
benchmark-evidence tooling (pam daemon/up/deploy/benchmark...).

Everything that starts pamd runs with a sandboxed HOME/XDG_* and its own
PAM_MANAGER_STATE_DIR/PAM_MANAGER_RUNTIME_DIR; cleanup stops the daemon with
that environment and then kills only processes whose environment carries the
test's own state directory (exact PIDs, never a group)."""

import base64
import csv
import hashlib
import json
import os
import shutil
import signal
import socket
import stat
import subprocess
import threading
import time

from lib import (Gap, Skip, c_core_refused, ensure, eq, fixture, free_port, remove, require_vendor, run_pam,
                 temporary_path, test, text)
import lib


def _benchmark(*parts):
    return os.path.join(lib.REPO, "benchmarks", *parts)


def _write(path, content, mode=None):
    directory = os.path.dirname(path)
    if directory:
        os.makedirs(directory, exist_ok=True)
    with open(path, "wb" if isinstance(content, bytes) else "w") as handle:
        handle.write(content)
    if mode is not None:
        os.chmod(path, mode)


def _load(path):
    with open(path, "rb") as handle:
        return json.loads(handle.read())


def _json(stdout, stderr=b"", what="stdout"):
    try:
        return json.loads(stdout)
    except ValueError as error:
        raise AssertionError("%s is not JSON (%s): stdout=%s stderr=%s" % (what, error, text(stdout)[:600],
                                                                           text(stderr)[:600]))


def _ok(result, what):
    code, stdout, stderr = result
    ensure(code == 0, "%s exited %d: stdout=%s stderr=%s" % (what, code, text(stdout)[:600], text(stderr)[:1200]))
    return result


def _json_compact(value):
    """serde_json::Value::to_string (compact, sorted keys)."""
    return json.dumps(value, sort_keys=True, separators=(",", ":"), ensure_ascii=False)


# --------------------------------------------------------------------------
# Sandboxed process manager


def _processes_with(marker):
    pids = []
    needle = marker.encode()
    for entry in os.listdir("/proc"):
        if not entry.isdigit() or int(entry) == os.getpid():
            continue
        try:
            with open("/proc/%s/environ" % entry, "rb") as handle:
                if needle in handle.read():
                    pids.append(int(entry))
        except OSError:
            continue
    return pids


class Manager:
    """PAM_MANAGER_STATE_DIR=state, PAM_MANAGER_RUNTIME_DIR=state/runtime
    (run_managed_pam) or an explicit runtime (run_manager_daemon)."""

    def __init__(self, context, state, runtime=None):
        self.state = state
        self.runtime = runtime or os.path.join(state, "runtime")
        self.home = temporary_path("manager-home")
        for name in ("home", "config", "data", "state", "cache", "run"):
            os.makedirs(os.path.join(self.home, name), mode=0o700)
        self.env = {
            "PAM_MANAGER_STATE_DIR": state,
            "PAM_MANAGER_RUNTIME_DIR": self.runtime,
            "HOME": os.path.join(self.home, "home"),
            "XDG_CONFIG_HOME": os.path.join(self.home, "config"),
            "XDG_DATA_HOME": os.path.join(self.home, "data"),
            "XDG_STATE_HOME": os.path.join(self.home, "state"),
            "XDG_CACHE_HOME": os.path.join(self.home, "cache"),
            "XDG_RUNTIME_DIR": os.path.join(self.home, "run"),
            "PAM_MANAGER_TEST_MARKER": state,
        }
        context.defer(self.cleanup)

    def run(self, arguments, cwd, port=None, timeout=120):
        env = dict(self.env)
        if port is not None:
            env["PAM_TEST_PORT"] = str(port)
        return run_pam(arguments, env=env, cwd=cwd, timeout=timeout)

    def cleanup(self):
        try:
            run_pam(["daemon", "stop"], env=self.env, cwd=lib.WORKSPACE["root"], timeout=30)
        except AssertionError:
            pass
        for _ in range(3):
            pids = _processes_with(self.state)
            if not pids:
                break
            for pid in pids:
                try:
                    os.kill(pid, signal.SIGKILL)
                except ProcessLookupError:
                    pass
            time.sleep(0.1)
        remove(self.state)
        remove(self.home)


def _dashboard_request(port, path, authorization=None):
    lines = "GET %s HTTP/1.1\r\nHost: 127.0.0.1\r\n" % path
    if authorization is not None:
        lines += "Authorization: %s\r\n" % authorization
    lines += "Connection: close\r\n\r\n"
    return text(lib.raw_request(port, lines))


class FixedHttpServer:
    def __init__(self, context, body):
        self.body = body.encode()
        self.listener = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        self.listener.bind(("127.0.0.1", 0))
        self.listener.listen(128)
        self.listener.settimeout(0.05)
        self.port = self.listener.getsockname()[1]
        self.running = True
        self.thread = threading.Thread(target=self._serve, daemon=True)
        self.thread.start()
        context.defer(self.stop)

    def _serve(self):
        while self.running:
            try:
                stream, _ = self.listener.accept()
            except socket.timeout:
                continue
            except OSError:
                break
            try:
                stream.settimeout(5)
                try:
                    stream.recv(4096)
                except OSError:
                    pass
                stream.sendall(b"HTTP/1.1 200 OK\r\nContent-Length: %d\r\nConnection: close\r\n\r\n%s"
                               % (len(self.body), self.body))
            except OSError:
                pass
            finally:
                stream.close()

    def stop(self):
        self.running = False
        self.thread.join(5)
        self.listener.close()


def _traffic_request(port, affinity):
    return text(lib.raw_request(
        port,
        "GET /probe HTTP/1.1\r\nHost: localhost\r\nCookie: pam_affinity=%s\r\nConnection: close\r\n\r\n" % affinity,
    ))


def _refused_or(result, what):
    """GAP-C when the C core explicitly refuses the command."""
    code, stdout, stderr = result
    if code != 0 and c_core_refused(stderr):
        raise Gap("%s: %s" % (what, text(stderr).strip()[:300]))
    return result


# --------------------------------------------------------------------------
# Project tooling


@test
def format_and_lint_preserve_the_default_source_target(context):
    project = temporary_path("format-default-target")
    context.defer(lambda: remove(project))
    os.makedirs(os.path.join(project, "src"))
    os.makedirs(os.path.join(project, "vendor", "bin"))
    _write(os.path.join(project, "pam.json"), '{"schema":1,"type":2,"name":"Format target test"}')
    _write(os.path.join(project, "src", "Example.pam"), "<template></template>\n")
    _write(
        os.path.join(project, "vendor", "bin", "pam-native-format"),
        "<?php file_put_contents(getcwd().'/format-arguments.txt', implode('|', array_slice($argv, 1)).PHP_EOL,"
        " FILE_APPEND);\n",
    )
    code, _, stderr = run_pam(["format", "--check"], cwd=project)
    ensure(code == 0, "pam format --check exited %d: %s" % (code, text(stderr)))
    code, _, stderr = run_pam(["lint"], cwd=project)
    ensure(code == 0, "pam lint exited %d: %s" % (code, text(stderr)))
    path = os.path.join(project, "format-arguments.txt")
    ensure(os.path.isfile(path), "the formatter never ran (no format-arguments.txt)")
    with open(path) as handle:
        eq(handle.read(), "--check|src\n--check|src\n", "formatter arguments")


@test
def contextual_desktop_dev_delegates_without_requiring_a_project_argument(context):
    project = temporary_path("desktop-contextual-dev")
    context.defer(lambda: remove(project))
    package = os.path.join(project, "vendor", "pushinbr", "pam-desktop")
    os.makedirs(package)
    os.makedirs(os.path.join(project, "vendor", "composer"))
    _write(os.path.join(project, "pam.json"), '{"schema":1,"type":4,"name":"Desktop test"}')
    _write(os.path.join(project, "vendor", "autoload.php"), "<?php")
    _write(
        os.path.join(project, "vendor", "composer", "installed.json"),
        '{"packages":[{"name":"pushinbr/pam-desktop","install-path":"../pushinbr/pam-desktop","extra":{"pam":'
        '{"commands":{"desktop":{"bin":"pam-desktop","description":"Desktop test command"}}}}}]}',
    )
    _write(os.path.join(package, "pam-desktop"), "#!/bin/sh\nprintf '%s\\n' \"$@\"\n", 0o755)
    for arguments in (["dev"], ["dev", "."]):
        code, stdout, stderr = run_pam(arguments, cwd=project)
        ensure(code == 0, "pam %s exited %d: %s" % (" ".join(arguments), code, text(stderr)))
        eq(text(stdout), "dev\n.\n", "pam %s stdout" % " ".join(arguments))


@test
def dev_enforces_the_artifact_budget_and_cleans_after_the_session(context):
    # src/main.rs `dev`: dev_artifact_budget() and enforce_dev_artifact_budget()
    # before the session, clean_after_dev() once it ends (here a PAM Desktop
    # delegation, which returns as soon as the package command exits).
    project = temporary_path("dev-artifact-budget")
    context.defer(lambda: remove(project))
    package = os.path.join(project, "vendor", "pushinbr", "pam-desktop")
    os.makedirs(package)
    os.makedirs(os.path.join(project, "vendor", "composer"))
    _write(os.path.join(project, "pam.json"), '{"schema":1,"type":4,"name":"Budget test"}')
    _write(os.path.join(project, "vendor", "autoload.php"), "<?php")
    _write(
        os.path.join(project, "vendor", "composer", "installed.json"),
        '{"packages":[{"name":"pushinbr/pam-desktop","install-path":"../pushinbr/pam-desktop","extra":{"pam":'
        '{"commands":{"desktop":{"bin":"pam-desktop","description":"Desktop test command"}}}}}]}',
    )
    _write(os.path.join(package, "pam-desktop"),
           "#!/bin/sh\nif [ -d .pam/cache ]; then echo cache=present; else echo cache=absent; fi\n", 0o755)
    cache = os.path.join(project, ".pam", "cache")
    build = os.path.join(project, "target")

    def artifacts(size):
        os.makedirs(cache, exist_ok=True)
        os.makedirs(build, exist_ok=True)
        with open(os.path.join(cache, "entry"), "wb") as handle:
            handle.truncate(size)  # sparse: counted by length, no disk used
        _write(os.path.join(build, "output"), "built")

    artifacts(16)
    for value, message in (("abc", "PAM_DEV_ARTIFACT_BUDGET_BYTES must be an integer byte count"),
                           ("1", "PAM_DEV_ARTIFACT_BUDGET_BYTES must be between 268435456 and 8589934592")):
        code, stdout, stderr = run_pam(["dev"], cwd=project, env={"PAM_DEV_ARTIFACT_BUDGET_BYTES": value})
        ensure(code != 0, "pam dev with budget %r must fail" % value)
        ensure(message in text(stderr), text(stderr))
        eq(text(stdout), "", "pam dev with budget %r stdout" % value)
        ensure(os.path.isdir(cache) and os.path.isdir(build), "an invalid budget must not clean")

    code, stdout, stderr = run_pam(["dev"], cwd=project, env={"PAM_DEV_ARTIFACT_BUDGET_BYTES": None})
    ensure(code == 0, "pam dev exited %d: %s" % (code, text(stderr)))
    eq(text(stdout), "cache=present\n", "within budget: nothing is cleaned before the session")
    ensure(not os.path.exists(cache), "post-dev cleanup left .pam/cache")
    ensure(not os.path.exists(build), "post-dev cleanup left target")
    ensure(os.path.isdir(os.path.join(project, ".pam")), "post-dev cleanup removed .pam itself")

    artifacts(300 * 1024 * 1024)
    code, stdout, stderr = run_pam(["dev"], cwd=project, env={"PAM_DEV_ARTIFACT_BUDGET_BYTES": str(256 * 1024 * 1024)})
    ensure(code == 0, "pam dev over budget exited %d: %s" % (code, text(stderr)))
    ensure("PAM development artifacts reached 300.0 MiB (budget 256.0 MiB). Cleaning regenerable project outputs "
           "before starting dev." in text(stderr), text(stderr))
    output = text(stdout)
    ensure("PAM / CLEAN" in output and "Removed" in output, output)
    ensure(output.endswith("cache=absent\n"), "over budget: artifacts are cleaned before the session: " + output)
    ensure(not os.path.exists(cache) and not os.path.exists(build), "over budget: artifacts survive")


@test
def derives_a_bounded_explainable_composer_extension_profile(context):
    require_vendor()
    project = temporary_path("composer-extension-profile")
    context.defer(lambda: remove(project))
    os.mkdir(project)
    manifest = '{"require":{"ext-json":"*"},"require-dev":{"ext-pam_missing_test":"*"}}'
    _write(os.path.join(project, "composer.json"), manifest)
    _write(
        os.path.join(project, "composer.lock"),
        '{"content-hash":"ff17aa792baa38e4862573aa737743c0","packages":[],"packages-dev":[]}',
    )

    code, stdout, stderr = run_pam(["extensions", project, "--no-dev", "--json"])
    ensure(code == 0, text(stderr))
    production = _json(stdout, stderr)
    eq(production.get("schemaVersion"), 1, "schemaVersion")
    eq(production.get("stateCode"), 3, "stateCode")
    eq(production.get("ready"), True, "ready")
    eq(production.get("includeDev"), False, "includeDev")
    eq(production.get("builtinExtensions"), ["json"], "builtinExtensions")
    eq(production.get("selectedExtensions"), [], "selectedExtensions")
    eq(production["requirements"][0]["sources"][0]["sourceCode"], 1, "requirements[0].sources[0].sourceCode")
    eq(len(production["manifestSha256"]), 64, "manifestSha256 length")
    eq(len(production["lockSha256"]), 64, "lockSha256 length")
    eq(production.get("lockContentHash"), "ff17aa792baa38e4862573aa737743c0", "lockContentHash")

    code, stdout, stderr = run_pam(["extensions", project, "--no-dev", "--toml"])
    ensure(code == 0, text(stderr))
    toml = text(stdout)
    for needle in ("[applications.APP.php_extension_profile]", "kind_code = 1", "extensions = []",
                   production["manifestSha256"]):
        ensure(needle in toml, "--toml lacks %r: %s" % (needle, toml))

    shutil.copy(fixture("server.php"), os.path.join(project, "index.php"))
    config = os.path.join(project, "pam.toml")
    _write(config, """schema_version = 1

[applications.profiled]
kind_code = 1
script = "index.php"
cwd = "."

[applications.profiled.php_extension_profile]
kind_code = 1
manifest_sha256 = "%s"
lock_sha256 = "%s"
lock_content_hash = "%s"
extensions = []
""" % (production["manifestSha256"], production["lockSha256"], production["lockContentHash"]))
    code, _, stderr = run_pam(["config:check", config, "--json"], cwd=project)
    ensure(code == 0, "config:check exited %d: %s" % (code, text(stderr)))
    _write(
        os.path.join(project, "composer.json"),
        '{\n  "require": {"ext-json": "*"},\n  "require-dev": {"ext-pam_missing_test": "*"}\n}\n',
    )
    code, _, stderr = run_pam(["config:check", config, "--json"], cwd=project)
    ensure(code != 0, "config:check must fail on a drifted composer.json")
    ensure("drifted at manifest_sha256" in text(stderr), text(stderr))

    _write(os.path.join(project, "composer.json"), manifest)
    code, stdout, stderr = run_pam(["extensions", project, "--json"])
    eq(code, 1, "pam extensions --json (dev) exit code (stderr=%s)" % text(stderr))
    development = _json(stdout, stderr)
    eq(development.get("stateCode"), 2, "dev stateCode")
    eq(development.get("ready"), False, "dev ready")
    eq(development.get("missingExtensions"), ["pam_missing_test"], "missingExtensions")
    eq(development["requirements"][1]["sources"][0]["sourceCode"], 2, "requirements[1].sources[0].sourceCode")
    _write(
        os.path.join(project, "composer.json"),
        '{"require":{"ext-json":"*","ext-filter":"*"},"require-dev":{"ext-pam_missing_test":"*"}}',
    )
    code, _, stderr = run_pam(["extensions", project, "--no-dev", "--json"])
    ensure(code != 0, "a stale composer.lock must fail")
    ensure("composer.lock is stale" in text(stderr), text(stderr))


# --------------------------------------------------------------------------
# Benchmark evidence tooling


@test
def creates_and_verifies_benchmark_evidence_manifests(context):
    results = temporary_path("benchmark-evidence")
    context.defer(lambda: remove(results))
    os.makedirs(results)
    _write(os.path.join(results, "metadata.json"), '{"source":{"commit":"abc","dirty":false},"parameters":{"workers":1}}')
    _write(
        os.path.join(results, "report.json"),
        '{"measurement_gate":{"passed":true},"dynamic_gate":{"passed_frankenphp":true,"p99_passed":true,'
        '"zero_errors":true}}',
    )
    _write(os.path.join(results, "pam.round-1.txt"), "Requests/sec: 100\n")
    script = _benchmark("octane", "evidence-manifest.php")
    _ok(run_pam([script, results, "1"]), "evidence-manifest.php create")
    manifest = _load(os.path.join(results, "evidence-manifest.json"))
    eq(manifest.get("schema_version"), 1, "schema_version")
    eq(manifest.get("suite_id"), 1, "suite_id")
    eq(manifest["gates"].get("measurement"), True, "gates.measurement")
    eq(manifest["gates"].get("dynamic"), True, "gates.dynamic")
    eq(len(manifest["artifacts"]), 3, "artifacts")
    _ok(run_pam([script, results, "1", "--verify"]), "evidence-manifest.php --verify")
    _write(os.path.join(results, "pam.round-1.txt"), "tampered\n")
    code, _, stderr = run_pam([script, results, "1", "--verify"])
    ensure(code != 0, "--verify must fail after tampering")
    ensure("do not match" in text(stderr), text(stderr))


@test
def octane_measurement_gate_needs_every_runtime_php_version(context):
    results = temporary_path("octane-gate")
    context.defer(lambda: remove(results))
    os.makedirs(results)
    _write(os.path.join(results, "metadata.json"), '{"source":{"dirty":false}}')
    ini = {"opcache.enable": "1", "opcache.validate_timestamps": "0", "opcache.jit": "tracing",
           "opcache.jit_buffer_size": "128M"}
    runtimes = ["pam", "frankenphp", "frankenphp-match", "openswoole"]

    def gate(without_version=None):
        for runtime in runtimes:
            identity = {"php_version": "8.5.14", "opcache": True, "jit_enabled": True, "debug": False, "ini": ini}
            if runtime == without_version:
                del identity["php_version"]
            _write(os.path.join(results, "runtime.%s.json" % runtime), json.dumps(identity))
        _, stdout, stderr = _ok(run_pam([_benchmark("octane", "aggregate.php"), results]), "aggregate.php")
        return _json(stdout, stderr)["measurement_gate"]

    complete = gate()
    eq(complete["same_php_version"], "8.5.14", "same_php_version with every version")
    eq(complete["runtime_preflight_passed"], True, "runtime_preflight_passed with every version")
    missing = gate(without_version="openswoole")
    eq(missing["same_php_version"], False, "same_php_version with a runtime that reported none")
    eq(missing["runtime_preflight_passed"], False, "runtime_preflight_passed with a runtime that reported none")


_WRK_OUTPUT = """Running 15s test @ http://127.0.0.1:38080/api/blade
  4 threads and 128 connections
  Latency Distribution
     50%%   50.00ms
     75%%   55.00ms
     90%%   60.00ms
     99%%   %s
  %d requests in 15.00s, 12.34MB read
Requests/sec:   %s
Transfer/sec:      1.23MB
"""


@test
def octane_round_records_server_cores_and_cpu_per_request(context):
    results = temporary_path("octane-wrk-cpu")
    context.defer(lambda: remove(results))
    os.makedirs(results)
    script = _benchmark("octane", "parse-wrk.php")
    output = os.path.join(results, "pam-blade.round-1.txt")
    _write(output, _WRK_OUTPUT % ("70.00ms", 30000, "2000.00"))
    # 1,800 ticks at 100 per second = 18 s of CPU over a 15 s round.
    _ok(run_pam([script, "pam-blade", "1", output, "1800", "100", "15000000000"]), "parse-wrk.php with CPU")
    round_ = _load(os.path.join(results, "pam-blade.round-1.json"))
    eq(round_["requests"], 30000, "requests")
    eq(round_["server_cpu_seconds"], 18.0, "server_cpu_seconds")
    eq(round_["server_cores"], 1.2, "server_cores")
    eq(round_["cpu_us_per_request"], 600.0, "cpu_us_per_request")
    _ok(run_pam([script, "pam-blade", "1", output]), "parse-wrk.php without CPU")
    round_ = _load(os.path.join(results, "pam-blade.round-1.json"))
    ensure("server_cores" not in round_, "no CPU fields without a sample: %r" % round_)
    code, _, _ = run_pam([script, "pam-blade", "1", output, "1800"])
    eq(code, 64, "a partial CPU sample is a usage error")


def _octane_round(directory, name, round_, rps, cores, cpu_us):
    _write(os.path.join(directory, "%s.round-%d.json" % (name, round_)), json.dumps({
        "schema_version": 1, "runtime": name, "round": round_, "requests": int(rps * 15), "rps": rps,
        "latency": {"p50_us": 50000, "p75_us": 55000, "p90_us": 60000, "p99_us": 70000}, "errors": 0,
        "server_cpu_seconds": round(cpu_us * rps * 15 / 1e6, 3), "server_cores": cores, "cpu_us_per_request": cpu_us,
    }))


@test
def octane_one_cpu_pass_is_summarized_gated_and_exported(context):
    results = temporary_path("octane-one-cpu")
    context.defer(lambda: remove(results))
    one_cpu = os.path.join(results, "one-cpu")
    os.makedirs(one_cpu)
    _write(os.path.join(results, "metadata.json"), json.dumps({
        "generated_at": "2026-12-27T01:00:00+00:00",
        "source": {"commit": "abc", "dirty": False},
        "host": {"cpu": "Test CPU", "logical_cpus": 4, "kernel": "6.0", "load_average": "0.1"},
        "parameters": {"workers": 1, "threads": 4, "connections": 128, "duration": "15s", "warmup_duration": "5s",
                       "rounds": 5, "server_cpuset": "0-1", "load_cpuset": "2-3", "one_cpu_cpuset": "0",
                       "runtime_order": ["pam", "frankenphp-match"]},
        "tools": {"wrk": "wrk 4.2.0", "pam_version": "pam 2.2.43", "pam_sha256": "00", "frankenphp_image": "f",
                  "openswoole_image": "o", "openswoole_dockerfile_sha256": "00"},
    }))
    for round_ in range(1, 6):
        _octane_round(results, "pam-blade", round_, 2400.0, 1.0, 416.0)
        _octane_round(results, "frankenphp-match-blade", round_, 2220.0, 1.116, 502.0)
        _octane_round(one_cpu, "pam-blade", round_, 2380.0, 1.0, 420.0)
        _octane_round(one_cpu, "frankenphp-match-blade", round_, 1890.0, 1.0, 528.0)
    _, stdout, stderr = _ok(run_pam([_benchmark("octane", "aggregate.php"), results]), "aggregate.php")
    report = _json(stdout, stderr)
    eq(report["summary"]["frankenphp-match-blade"]["median_server_cores"], 1.116, "main pass cores")
    eq(report["comparison"]["blade_frankenphp_match_rps_ratio"], 1.081, "main pass rps ratio")
    eq(report["comparison"]["blade_frankenphp_match_cpu_per_request_ratio"], 0.829, "main pass CPU ratio")
    eq(report["one_cpu"]["server_cpuset"], "0", "one-CPU cpuset")
    eq(report["one_cpu"]["comparison"]["blade_frankenphp_match_rps_ratio"], 1.259, "one-CPU rps ratio")
    eq(report["one_cpu"]["comparison"]["blade_frankenphp_match_cpu_per_request_ratio"], 0.795, "one-CPU CPU ratio")
    incomplete = report["measurement_gate"]["unstable_or_incomplete_runtimes"]
    ensure("one-cpu/openswoole-database" in incomplete, "a missing one-CPU scenario fails the gate: %r" % incomplete)
    ensure("one-cpu/pam-blade" not in incomplete, "a measured one-CPU scenario passes: %r" % incomplete)
    eq(report["measurement_gate"]["passed"], False, "measurement gate with missing one-CPU scenarios")

    published = os.path.join(results, "published")
    _ok(run_pam([_benchmark("octane", "export-results.php"), results, published]), "export-results.php")
    with open(os.path.join(published, "20261227T010000Z.csv")) as handle:
        rows = list(csv.DictReader(handle))
    eq(len(rows), 20, "rows of both passes")
    eq(rows[0]["server_cpuset"], "0-1", "main pass first")
    eq((rows[0]["runtime"], rows[0]["server_cores"], rows[0]["cpu_us_per_request"]), ("pam", "1.000", "416.0"),
       "main pass CPU columns")
    eq((rows[-1]["server_cpuset"], rows[-1]["runtime"], rows[-1]["cpu_us_per_request"]),
       ("0", "frankenphp-match", "528.0"), "one-CPU rows last")
    with open(os.path.join(published, "20261227T010000Z.env")) as handle:
        env = handle.read()
    ensure("server cpus: 0-1, wrk cpus: 2-3, one-CPU pass on cpu 0\n" in env, env)


@test
def creates_and_verifies_manager_recovery_evidence(context):
    results = temporary_path("manager-recovery-evidence")
    context.defer(lambda: remove(results))
    os.makedirs(results)
    _write(os.path.join(results, "metadata.json"), '{"source":{"commit":"abc","dirty":false},"parameters":{"rounds":3}}')
    _write(os.path.join(results, "recovery.csv"), "round,recovery_millis,success\n1,100,1\n2,150,1\n3,200,1\n")
    _write(
        os.path.join(results, "recovery-phases.csv"),
        "round,detection_millis,backoff_millis,readiness_millis,accounted_millis,success\n1,10,10,70,90,1\n"
        "2,15,10,110,135,1\n3,20,10,150,180,1\n",
    )
    _write(os.path.join(results, "resources.json"), '{"daemon_rss_before_bytes":1000000,"daemon_rss_after_bytes":2000000}')
    _write(
        os.path.join(results, "worker-startup.csv"),
        "round,workers,spawn_spread_millis,spawn_to_ready_p95_millis,spawn_to_ready_maximum_millis,"
        "spawn_to_process_p95_millis,php_engine_p95_millis,spawn_to_engine_p95_millis,composer_p95_millis,"
        "runtime_bootstrap_p95_millis,application_p95_millis,success\n1,4,3,70,75,8,12,20,5,10,35,1\n"
        "2,4,4,110,115,12,18,30,6,11,63,1\n3,4,5,150,155,16,24,40,7,12,91,1\n",
    )
    script = _benchmark("process-manager", "recovery-report.php")
    report_path = os.path.join(results, "recovery-report.json")
    _ok(run_pam([script, results, "500", "2000000", "25", "20", "160"]), "recovery-report.php")
    report = _load(report_path)
    checks = [
        (report["suite_code"], 5, "suite_code"),
        (report["recovery_millis"]["p50"], 150, "recovery_millis.p50"),
        (report["recovery_millis"]["p95"], 200, "recovery_millis.p95"),
        (report["recovery_phases"]["detection_millis"]["p95"], 20, "detection p95"),
        (report["recovery_phases"]["backoff_millis"]["p50"], 10, "backoff p50"),
        (report["recovery_phases"]["readiness_millis"]["p95"], 150, "readiness p95"),
        (report["worker_startup"]["workers"], 4, "worker_startup.workers"),
        (report["worker_startup"]["spawn_spread_millis"]["p95"], 5, "spawn_spread p95"),
        (report["worker_startup"]["spawn_to_ready_p95_millis"]["p95"], 150, "spawn_to_ready p95"),
        (report["worker_startup"]["spawn_to_engine_p95_millis"]["p95"], 40, "spawn_to_engine p95"),
        (report["worker_startup"]["application_p95_millis"]["p50"], 63, "application p50"),
        (report["gate_codes"]["success"], 1, "gate success"),
        (report["gate_codes"]["detection"], 1, "gate detection"),
        (report["gate_codes"]["backoff"], 1, "gate backoff"),
        (report["gate_codes"]["readiness"], 1, "gate readiness"),
        (report["passed"], True, "passed"),
    ]
    for actual, expected, label in checks:
        eq(actual, expected, label)
    code, _, _ = run_pam([script, results, "100", "2000000", "25", "20", "160"])
    ensure(code != 0, "a 100 ms p95 gate must fail")
    failed = _load(report_path)
    eq(failed["gate_codes"]["latency"], 2, "failed gate latency")
    eq(failed["passed"], False, "failed passed")
    code, _, _ = run_pam([script, results, "500", "2000000", "15", "20", "160"])
    ensure(code != 0, "a 15 ms detection gate must fail")
    failed = _load(report_path)
    eq(failed["gate_codes"]["detection"], 2, "failed phase gate detection")
    eq(failed["passed"], False, "failed phase passed")
    _ok(run_pam([script, results, "500", "2000000", "25", "20", "160"]), "recovery-report.php rerun")

    manifest = _benchmark("octane", "evidence-manifest.php")
    _ok(run_pam([manifest, results, "5"]), "evidence-manifest.php 5")
    _ok(run_pam([manifest, results, "5", "--verify"]), "evidence-manifest.php 5 --verify")
    _write(os.path.join(results, "recovery.csv"), "tampered\n")
    code, _, _ = run_pam([manifest, results, "5", "--verify"])
    ensure(code != 0, "--verify must fail after tampering recovery.csv")


@test
def compares_pam_and_pm2_recovery_without_conflating_topologies(context):
    results = temporary_path("manager-recovery-comparison")
    context.defer(lambda: remove(results))
    for system in ("pam", "pm2"):
        _write(os.path.join(results, system, "resources.json"),
               '{"daemon_rss_before_bytes":1000000,"daemon_rss_after_bytes":1250000}')
    _write(os.path.join(results, "pam", "recovery.csv"), "round,recovery_millis,success\n1,600,1\n2,650,1\n3,700,1\n")
    _write(os.path.join(results, "pm2", "recovery.csv"), "round,recovery_millis,success\n1,100,1\n2,110,1\n3,120,1\n")
    _write(os.path.join(results, "metadata.json"), '{"source":{"commit":"abc","dirty":false},"parameters":{"rounds":3}}')
    _ok(run_pam([_benchmark("process-manager", "comparison-report.php"), results]), "comparison-report.php")
    report = _load(os.path.join(results, "comparison-report.json"))
    eq(report["suite_code"], 6, "suite_code")
    eq(report["systems"]["pam"]["topology_code"], 1, "pam topology_code")
    eq(report["systems"]["pm2"]["topology_code"], 2, "pm2 topology_code")
    eq(report["comparison"]["p95_delta_millis"], 580, "p95_delta_millis")
    eq(report["comparison"]["rss_not_directly_comparable"], True, "rss_not_directly_comparable")
    eq(report["passed"], True, "passed")
    manifest = _benchmark("octane", "evidence-manifest.php")
    _ok(run_pam([manifest, results, "6"]), "evidence-manifest.php 6")
    _ok(run_pam([manifest, results, "6", "--verify"]), "evidence-manifest.php 6 --verify")


@test
def aggregates_and_verifies_manager_recovery_worker_matrix(context):
    results = temporary_path("manager-recovery-worker-matrix")
    context.defer(lambda: remove(results))
    for index, workers in enumerate((1, 4, 16)):
        directory = os.path.join(results, "workers-%d" % workers)
        _write(
            os.path.join(directory, "metadata.json"),
            '{"source":{"commit":"abc","dirty":false},"host":{"kernel":"Linux"},"tools":{"pam_sha256":"sha",'
            '"pam_native_commit":"native"},"parameters":{"rounds":3,"workers":%d}}' % workers,
        )
        _write(
            os.path.join(directory, "recovery-report.json"),
            '{"schema_version":1,"suite_code":5,"rounds":3,"successful_rounds":3,"recovery_millis":{"p50":%d,'
            '"p95":%d,"maximum":%d},"recovery_phases":{"readiness_millis":{"p50":50,"p95":60,"maximum":70}},'
            '"worker_startup":{"workers":%d,"spawn_spread_millis":{"p50":2,"p95":3,"maximum":3},'
            '"spawn_to_ready_p95_millis":{"p50":50,"p95":60,"maximum":60},"spawn_to_ready_maximum_millis":'
            '{"p50":55,"p95":65,"maximum":65}},"daemon_rss_growth_bytes":0,"thresholds":{"maximum_p95_millis":500},'
            '"gate_codes":{"success":1,"latency":1,"detection":1,"backoff":1,"readiness":1,"resources":1},'
            '"passed":true}' % (100 + index, 110 + index, 120 + index, workers),
        )
    _ok(run_pam([_benchmark("process-manager", "worker-matrix-report.php"), results]), "worker-matrix-report.php")
    report = _load(os.path.join(results, "worker-matrix-report.json"))
    eq(report["suite_code"], 7, "suite_code")
    eq(report["configurations"][0]["configuration_code"], 1, "configurations[0].configuration_code")
    eq(report["configurations"][1]["workers"], 4, "configurations[1].workers")
    eq(report["configurations"][2]["workers"], 16, "configurations[2].workers")
    eq(report["gate_codes"]["all_configurations"], 1, "gate all_configurations")
    eq(report["gate_codes"]["equivalent_rounds"], 1, "gate equivalent_rounds")
    eq(report["passed"], True, "passed")
    manifest = _benchmark("octane", "evidence-manifest.php")
    _ok(run_pam([manifest, results, "7"]), "evidence-manifest.php 7")
    _ok(run_pam([manifest, results, "7", "--verify"]), "evidence-manifest.php 7 --verify")


@test
def compares_compatible_and_isolated_php_extension_profiles(context):
    results = temporary_path("manager-recovery-extension-profile")
    context.defer(lambda: remove(results))
    os.makedirs(results)
    _write(os.path.join(results, "composer-extension-profile.json"), lib.serde_compact({
        "schemaVersion": 1,
        "stateCode": 1,
        "ready": True,
        "includeDev": False,
        "manifestSha256": "a" * 64,
        "lockSha256": "b" * 64,
        "lockContentHash": "c" * 32,
        "selectedExtensions": ["iconv"],
    }))
    _write(os.path.join(results, "declarative-profile-check.json"),
           lib.serde_compact({"schemaVersion": 1, "valid": True, "applications": 1}))
    for name, extensions, total, readiness, engine in (
        ("compatible", [], 200, 130, 80),
        ("isolated", ["iconv"], 150, 90, 20),
    ):
        directory = os.path.join(results, name)
        _write(os.path.join(directory, "metadata.json"), lib.serde_compact({
            "source": {"commit": "abc", "dirty": False},
            "host": {"kernel": "Linux"},
            "tools": {"pam_sha256": "sha", "pam_native_commit": "native"},
            "parameters": {"rounds": 10, "workers": 16, "php_extensions": extensions},
        }))
        _write(os.path.join(directory, "recovery-report.json"), lib.serde_compact({
            "schema_version": 1,
            "suite_code": 5,
            "rounds": 10,
            "successful_rounds": 10,
            "recovery_millis": {"p50": total - 10, "p95": total, "maximum": total},
            "recovery_phases": {"readiness_millis": {"p50": readiness - 10, "p95": readiness, "maximum": readiness}},
            "worker_startup": {"workers": 16,
                               "php_engine_p95_millis": {"p50": engine - 5, "p95": engine, "maximum": engine}},
            "daemon_rss_growth_bytes": 0,
            "gate_codes": {"success": 1, "latency": 1, "detection": 1, "backoff": 1, "readiness": 1, "resources": 1},
            "passed": True,
        }))
    _ok(run_pam([_benchmark("process-manager", "extension-profile-report.php"), results]),
        "extension-profile-report.php")
    report = _load(os.path.join(results, "extension-profile-report.json"))
    eq(report["suite_code"], 8, "suite_code")
    eq(report["gate_codes"]["declarative_profile"], 1, "gate declarative_profile")
    eq(report["composer_profile"]["selected_extensions"][0], "iconv", "composer_profile.selected_extensions[0]")
    eq(report["gate_codes"]["composer_profile"], 1, "gate composer_profile")
    eq(report["configurations"][0]["profile_code"], 1, "configurations[0].profile_code")
    eq(report["configurations"][1]["profile_code"], 2, "configurations[1].profile_code")
    eq(report["isolated_minus_compatible_millis"]["recovery_p95"], -50, "isolated_minus_compatible recovery_p95")
    eq(report["isolated_improvement_basis_points"]["php_engine_p95"], 7500, "isolated_improvement php_engine_p95")
    eq(report["gate_codes"]["isolated_engine_not_slower"], 1, "gate isolated_engine_not_slower")
    eq(report["passed"], True, "passed")
    manifest = _benchmark("octane", "evidence-manifest.php")
    _ok(run_pam([manifest, results, "8"]), "evidence-manifest.php 8")
    _ok(run_pam([manifest, results, "8", "--verify"]), "evidence-manifest.php 8 --verify")


@test
def records_reproducible_soak_metadata(context):
    results = temporary_path("soak-metadata")
    context.defer(lambda: remove(results))
    os.makedirs(results)
    env = {
        "PAM_BENCH_BINARY": lib.BIN,
        "PAM_BENCH_WORKERS": "4",
        "PAM_BENCH_THREADS": "2",
        "PAM_BENCH_CONNECTIONS": "64",
        "PAM_BENCH_DURATION": "10m",
        "PAM_BENCH_WARMUP_DURATION": "5s",
        "PAM_BENCH_ROUNDS": "1",
        "PAM_BENCH_RUNTIME_ORDER": "pam",
        "PAM_BENCH_SOURCE_COMMIT": "test-source-commit",
        "PAM_SOAK_MAX_RSS_GROWTH_BYTES": "33554432",
        # CPU 0 is the default one-CPU cpuset on every CI runner: "0" must
        # not read as unset.
        "PAM_BENCH_SERVER_CPUSET": "0",
        "PAM_BENCH_LOAD_CPUSET": "1",
        "PAM_BENCH_ONE_CPU_CPUSET": "0",
    }
    _ok(run_pam([_benchmark("octane", "metadata.php"), results], env=env), "metadata.php")
    metadata = _load(os.path.join(results, "metadata.json"))
    eq(metadata["source"]["commit"], "test-source-commit", "source.commit")
    sha = metadata["tools"].get("pam_sha256")
    ensure(isinstance(sha, str) and sha, "tools.pam_sha256 is empty: %r" % sha)
    parameters = metadata["parameters"]
    eq(parameters["workers"], 4, "workers")
    eq(parameters["threads"], 2, "threads")
    eq(parameters["connections"], 64, "connections")
    eq(parameters["duration"], "10m", "duration")
    eq(parameters["runtime_order"][0], "pam", "runtime_order[0]")
    eq(parameters["soak_rss_growth_limit_bytes"], 33554432, "soak_rss_growth_limit_bytes")
    eq(parameters["server_cpuset"], "0", "server_cpuset")
    eq(parameters["load_cpuset"], "1", "load_cpuset")
    eq(parameters["one_cpu_cpuset"], "0", "one_cpu_cpuset")


@test
def evaluates_bounded_overload_evidence(context):
    results = temporary_path("overload-evidence")
    context.defer(lambda: remove(results))
    os.makedirs(results)
    samples = os.path.join(results, "samples.tsv")
    report = os.path.join(results, "overload-report.json")
    script = _benchmark("octane", "overload-report.php")
    _write(samples, "200\t\t0.051\n503\t1\t0.002\n503\t1\t0.003\n")
    _ok(run_pam([script, samples, report, "200"]), "overload-report.php")
    evidence = _load(report)
    eq(evidence["passed"], True, "passed")
    eq(evidence["requests"], 3, "requests")
    eq(evidence["status_counts"][0]["status"], 200, "status_counts[0]")
    eq(evidence["status_counts"][1]["status"], 503, "status_counts[1]")
    eq(evidence["retry_after_missing"], 0, "retry_after_missing")
    eq(evidence["recovery_status"], 200, "recovery_status")
    _write(samples, "200\t\t0.051\n503\t\t0.002\n")
    code, _, _ = run_pam([script, samples, report, "200"])
    ensure(code != 0, "a 503 without Retry-After must fail")
    evidence = _load(report)
    eq(evidence["passed"], False, "rejected passed")
    eq(evidence["retry_after_missing"], 1, "rejected retry_after_missing")


# --------------------------------------------------------------------------
# Process manager


@test
def manages_a_private_per_user_daemon(context):
    root = temporary_path("manager-daemon")
    context.defer(lambda: remove(root))
    state = os.path.join(root, "state")
    runtime = os.path.join(root, "runtime")
    manager = Manager(context, state, runtime)
    cwd = lib.WORKSPACE["root"]
    _ok(_refused_or(manager.run(["daemon", "start"], cwd), "pam daemon start"), "pam daemon start")
    code, stdout, stderr = manager.run(["daemon", "status"], cwd)
    ensure(code == 0, "pam daemon status exited %d: %s" % (code, text(stderr)))
    ensure("pamd is online" in text(stdout), text(stdout))
    eq(stat.S_IMODE(os.stat(runtime).st_mode), 0o700, "runtime dir mode")
    sock_path = os.path.join(runtime, "pamd.sock")
    eq(stat.S_IMODE(os.stat(sock_path).st_mode), 0o600, "pamd.sock mode")
    hostile = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
    hostile.settimeout(30)
    try:
        hostile.connect(sock_path)
        hostile.sendall(b"not-json")
        hostile.shutdown(socket.SHUT_WR)
        response = lib.read_to_end(hostile)
    finally:
        hostile.close()
    eq(_json(response, what="pamd answer to not-json").get("ok"), False, "pamd answer ok")
    _ok(manager.run(["daemon", "status"], cwd), "pam daemon status after a hostile client")
    _ok(manager.run(["daemon", "stop"], cwd), "pam daemon stop")
    ensure(not os.path.exists(sock_path), "pamd.sock survives daemon stop")


@test
def manages_a_detached_runtime_through_its_complete_lifecycle(context):
    require_vendor()
    state = temporary_path("process-manager-state")
    os.makedirs(state)
    manager = Manager(context, state)
    environment_file = os.path.join(state, "managed.env")
    _write(environment_file, "PAM_TEST_MANAGED_ENV='private-value'\n", 0o644)
    port = free_port()
    live_port = free_port()
    root = lib.WORKSPACE["root"]
    script = fixture("server.php")

    def managed(arguments):
        return manager.run(arguments, root, port)

    code, _, stderr = managed(["up", script, "--name", "managed-smoke", "--env-file", environment_file])
    _refused_or((code, b"", stderr), "pam up")
    ensure(code != 0, "pam up must refuse a group/world-readable env file")
    ensure("mode 0600" in text(stderr), text(stderr))
    os.chmod(environment_file, 0o600)

    started = _ok(managed(["up", script, "--name", "managed-smoke", "--workers", "1", "--php-extension", "iconv",
                           "--php-extension", "pdo", "--env-file", environment_file, "--json"]), "pam up --json")
    started = _json(started[1], started[2])
    original_pid = started["pid"]
    os.kill(int(original_pid), signal.SIGKILL)
    recovered = None
    for _ in range(60):
        time.sleep(0.1)
        code, stdout, _ = managed(["status", "managed-smoke", "--json"])
        try:
            snapshot = json.loads(stdout)
        except ValueError:
            continue
        if (code == 0 and snapshot.get("pid") != original_pid
                and ((snapshot.get("recovery") or {}).get("totalAutoRestartCount") or 0) >= 1):
            recovered = snapshot
            break
    ensure(recovered is not None, "pamd should recover an unexpectedly killed master")
    eq(recovered["desiredStateCode"], 1, "recovered desiredStateCode")
    eq(recovered["recovery"]["stateCode"], 3, "recovered recovery.stateCode")
    detected = recovered["recovery"]["lastExitDetectedAtMillis"]
    recovery_started = recovered["recovery"]["lastRecoveryStartedAtMillis"]
    recovery_ready = recovered["recovery"]["lastRecoveryReadyAtMillis"]
    ensure(detected <= recovery_started <= recovery_ready,
           "recovery timestamps out of order: %r %r %r" % (detected, recovery_started, recovery_ready))
    startup = recovered["workerStartup"]
    eq(startup["spawnSpreadMillis"], 0, "workerStartup.spawnSpreadMillis")
    for name in ("spawnToReadyP95Millis", "spawnToReadyMaximumMillis"):
        value = startup.get(name)
        ensure(isinstance(value, int) and value > 0, "workerStartup.%s = %r" % (name, value))
    phases = startup.get("phaseP95Millis")
    ensure(isinstance(phases, dict), "workerStartup.phaseP95Millis missing: workerStartup=%s" % _json_compact(startup))
    for phase in ("spawnToProcessMillis", "phpEngineMillis", "spawnToEngineMillis", "composerMillis",
                  "runtimeBootstrapMillis", "applicationMillis"):
        ensure(isinstance(phases.get(phase), int), "workerStartup.phaseP95Millis.%s = %r" % (phase, phases.get(phase)))
    eq(recovered["environmentFileConfigured"], True, "environmentFileConfigured")
    eq(recovered["phpExtensions"], ["iconv", "pdo"], "phpExtensions")
    recovered_text = _json_compact(recovered)
    ensure("private-value" not in recovered_text, "status leaks the env file value")
    ensure(environment_file not in recovered_text, "status leaks the env file path")
    ensure("private-value" in _dashboard_request(port, "/managed-env"), "the env file value never reached PHP")

    _write(os.path.join(state, "logs", "managed-smoke.out.log.1"), "needle-old-output\n")
    _write(os.path.join(state, "logs", "managed-smoke.out.log"), "ignored\nneedle-new-output\n")
    _write(os.path.join(state, "logs", "managed-smoke.error.log"), "needle-new-error\n")
    queried_logs = managed(["logs", "managed-smoke", "--both", "--include-rotated", "--query", "needle-", "--lines",
                            "3", "--json"])
    listed = managed(["ps", "--json"])
    scaled = managed(["scale", "managed-smoke", "2", "--json"])
    reloaded = managed(["reload", "managed-smoke", "--json"])
    restarted = managed(["restart", "managed-smoke", "--json"])
    _ok(managed(["daemon", "stop"]), "pam daemon stop (recycle)")
    _ok(managed(["daemon", "start"]), "pam daemon start (recycle)")
    history = _ok(managed(["monit:history", "managed-smoke", "--json"]), "pam monit:history")
    history = _json(history[1], history[2])
    eq(history["applications"][0]["entries"][0]["stateCode"], 1, "automatic history stateCode")
    history_recorded = managed(["monit:history", "managed-smoke", "--record", "--json"])
    dashboard_token = os.path.join(state, "dashboard-token")
    token = "0123456789abcdef0123456789abcdef"
    _write(dashboard_token, token, 0o644)
    listen = "127.0.0.1:%d" % live_port
    weak_token_rejected = managed(["dashboard:start", "--listen", listen, "--token-file", dashboard_token])
    os.chmod(dashboard_token, 0o600)
    live_started = managed(["dashboard:start", "--listen", listen, "--token-file", dashboard_token, "--json"])
    _ok(live_started, "pam dashboard:start")
    unauthorized_dashboard = _dashboard_request(live_port, "/")
    wrong_dashboard = _dashboard_request(live_port, "/", "Bearer wrong")
    authorized_dashboard = _dashboard_request(live_port, "/", "Bearer " + token)
    basic = base64.b64encode(("pam:" + token).encode()).decode()
    healthy_dashboard = _dashboard_request(live_port, "/health", "Basic " + basic)
    live_status = managed(["dashboard:status", "--json"])
    with open(os.path.join(state, "live-dashboard.json")) as handle:
        live_config = handle.read()
    remote_rejected = managed(["dashboard:start", "--listen", "0.0.0.0:9616", "--token-file", dashboard_token])
    live_stopped = managed(["dashboard:stop", "--json"])
    stopped_status = managed(["dashboard:status", "--json"])
    dashboard = os.path.join(state, "managed-dashboard.html")
    dashboard_created = managed(["dashboard", "--output", dashboard])
    dashboard_overwrite = managed(["dashboard", "--output", dashboard])
    history_path = os.path.join(state, "history", "managed-smoke.json")
    with open(history_path, "rb") as handle:
        history_bytes = handle.read()
    history_mode = stat.S_IMODE(os.stat(history_path).st_mode)
    saved = managed(["save", "--json"])
    stopped = managed(["stop", "managed-smoke", "--json"])
    time.sleep(0.6)
    intentionally_stopped = managed(["status", "managed-smoke", "--json"])
    resurrected = managed(["resurrect", "--json"])
    stopped_again = managed(["stop", "managed-smoke", "--json"])
    deleted = managed(["delete", "managed-smoke", "--json"])

    _ok(queried_logs, "pam logs --query")
    logs = _json(queried_logs[1], queried_logs[2])
    eq(logs["schemaVersion"], 1, "logs schemaVersion")
    eq(len(logs["entries"]), 3, "logs entries")
    eq(logs["entries"][0]["rotatedIndex"], 1, "logs entries[0].rotatedIndex")
    eq(logs["entries"][0]["streamCode"], 1, "logs entries[0].streamCode")
    eq(logs["entries"][2]["streamCode"], 2, "logs entries[2].streamCode")
    eq(logs["truncated"], False, "logs truncated")
    ensure("/logs/" not in _json_compact(logs), "logs leak the log path")
    _ok(listed, "pam ps --json")
    _ok(scaled, "pam scale")
    _ok(reloaded, "pam reload")
    _ok(restarted, "pam restart")
    _ok(history_recorded, "pam monit:history --record")
    resource_history = _json(history_recorded[1], history_recorded[2])
    eq(resource_history["schemaVersion"], 1, "history schemaVersion")
    eq(resource_history["sampleIntervalSeconds"], 60, "history sampleIntervalSeconds")
    eq(resource_history["retentionLimit"], 120, "history retentionLimit")
    eq(resource_history["applications"][0]["name"], "managed-smoke", "history application name")
    eq(resource_history["applications"][0]["entries"][0]["stateCode"], 1, "history entries[0].stateCode")
    ensure(resource_history["applications"][0]["entries"][0]["rssBytes"] > 0, "history rssBytes")
    ensure(len(history_bytes) < 1024 * 1024, "history file is %d bytes" % len(history_bytes))
    history_text = history_bytes.decode("utf-8")
    ensure(script not in history_text, "history leaks the script path")
    ensure("needle-new-output" not in history_text, "history leaks log contents")
    eq(history_mode, 0o600, "history file mode")
    ensure(unauthorized_dashboard.startswith("HTTP/1.1 401 Unauthorized"), unauthorized_dashboard[:300])
    ensure(weak_token_rejected[0] != 0, "dashboard:start must refuse a 0644 token file")
    ensure("owner-only" in text(weak_token_rejected[2]), text(weak_token_rejected[2]))
    ensure("WWW-Authenticate: Basic" in unauthorized_dashboard, unauthorized_dashboard[:300])
    ensure(wrong_dashboard.startswith("HTTP/1.1 401 Unauthorized"), wrong_dashboard[:300])
    ensure(authorized_dashboard.startswith("HTTP/1.1 200 OK"), authorized_dashboard[:300])
    for needle in ("Content-Security-Policy: default-src 'none'", "Cache-Control: no-store", "Live local view",
                   "managed-smoke"):
        ensure(needle in authorized_dashboard, "live dashboard lacks %r" % needle)
    for needle in (script, token, "<script"):
        ensure(needle not in authorized_dashboard, "live dashboard contains %r" % needle)
    ensure(healthy_dashboard.startswith("HTTP/1.1 200 OK"), healthy_dashboard[:300])
    ensure('"stateCode":1' in healthy_dashboard, healthy_dashboard[:500])
    _ok(live_status, "pam dashboard:status")
    live = _json(live_status[1], live_status[2])
    eq(live["stateCode"], 1, "dashboard:status stateCode")
    eq(live["online"], True, "dashboard:status online")
    ensure(token not in _json_compact(live), "dashboard:status leaks the token")
    ensure(token not in live_config, "live-dashboard.json holds the token")
    ensure(dashboard_token not in live_config, "live-dashboard.json holds the token path")
    ensure(remote_rejected[0] != 0, "dashboard:start must refuse 0.0.0.0")
    ensure("loopback" in text(remote_rejected[2]), text(remote_rejected[2]))
    _ok(live_stopped, "pam dashboard:stop")
    ensure(stopped_status[0] != 0, "dashboard:status must fail once stopped")
    eq(_json(stopped_status[1], stopped_status[2])["stateCode"], 2, "stopped dashboard stateCode")
    ensure(not os.path.exists(os.path.join(state, "runtime", "live-dashboard.json")), "runtime/live-dashboard.json")
    ensure(not os.path.exists(os.path.join(state, "live-dashboard.json")), "live-dashboard.json survives stop")
    _ok(dashboard_created, "pam dashboard --output")
    ensure(dashboard_overwrite[0] != 0, "pam dashboard --output must not overwrite")
    ensure("cannot create new manager dashboard" in text(dashboard_overwrite[2]), text(dashboard_overwrite[2]))
    with open(dashboard) as handle:
        dashboard_html = handle.read()
    ensure(len(dashboard_html) < 2 * 1024 * 1024, "dashboard is %d bytes" % len(dashboard_html))
    for needle in ("managed-smoke", "Online", "Resident memory", "Peak RSS"):
        ensure(needle in dashboard_html, "dashboard lacks %r" % needle)
    for needle in ("<script", script, "needle-new-output"):
        ensure(needle not in dashboard_html, "dashboard contains %r" % needle)
    ensure(any(signal_name in dashboard_html for signal_name in ("Stable", "Collecting", "Up ", "Down ")),
           "dashboard has no trend signal")
    eq(stat.S_IMODE(os.stat(dashboard).st_mode), 0o600, "dashboard mode")
    _ok(saved, "pam save")
    _ok(stopped, "pam stop")
    ensure(intentionally_stopped[0] != 0, "pam status of a stopped app must fail")
    stopped_snapshot = _json(intentionally_stopped[1], intentionally_stopped[2])
    eq(stopped_snapshot["stateCode"], 2, "stopped stateCode")
    eq(stopped_snapshot["desiredStateCode"], 2, "stopped desiredStateCode")
    eq(stopped_snapshot["recovery"]["stateCode"], 5, "stopped recovery.stateCode")
    _ok(resurrected, "pam resurrect")
    _ok(stopped_again, "pam stop (again)")
    _ok(deleted, "pam delete")
    eq(started["kindCode"], 1, "started kindCode")
    eq(started["stateCode"], 1, "started stateCode")
    eq(_json(listed[1])["applications"][0]["name"], "managed-smoke", "ps applications[0].name")
    eq(_json(scaled[1])["workers"], 2, "scaled workers")
    eq(_json(saved[1])["applications"][0]["desiredStateCode"], 1, "saved desiredStateCode")
    eq(_json(resurrected[1])["resurrected"][0], "managed-smoke", "resurrected[0]")
    ensure(started["pid"] != _json(restarted[1])["pid"], "restart kept the pid")
    ensure(not os.path.exists(os.path.join(state, "applications", "managed-smoke.json")), "app record survives delete")
    ensure(not os.path.exists(history_path), "history survives delete")
    _ok(managed(["daemon", "stop"]), "pam daemon stop")


@test
def replaces_a_live_master_after_bounded_health_check_failures(context):
    require_vendor()
    state = temporary_path("manager-health-check")
    manager = Manager(context, state)
    port = free_port()
    root = lib.WORKSPACE["root"]

    def managed(arguments):
        return manager.run(arguments, root, port)

    started = managed(["up", fixture("server.php"), "--name", "unhealthy-smoke", "--health-check-url",
                       "http://127.0.0.1:%d/block" % port, "--health-check-interval-ms", "250",
                       "--health-check-timeout-ms", "50", "--health-check-start-period-ms", "1000",
                       "--health-check-failures", "2", "--json"])
    _ok(_refused_or(started, "pam up"), "pam up")
    started = _json(started[1], started[2])
    original_pid = started["pid"]
    eq(started["healthCheck"]["configured"], True, "healthCheck.configured")
    eq(started["healthCheck"]["stateCode"], 5, "healthCheck.stateCode")
    eq(started["healthCheck"]["startPeriodMillis"], 1000, "healthCheck.startPeriodMillis")
    ensure("/block" not in _json_compact(started), "status leaks the health check URL")

    time.sleep(0.6)
    warming = managed(["status", "unhealthy-smoke", "--json"])
    warming = _json(warming[1], warming[2])
    eq(warming["pid"], original_pid, "warming pid")
    eq(warming["healthCheck"]["stateCode"], 5, "warming healthCheck.stateCode")
    eq(warming["healthCheck"].get("lastCheckedAtMillis"), None, "warming lastCheckedAtMillis")
    eq(warming["healthCheck"]["totalUnhealthyRestartCount"], 0, "warming totalUnhealthyRestartCount")

    recovered = None
    for _ in range(100):
        time.sleep(0.1)
        code, stdout, _ = managed(["status", "unhealthy-smoke", "--json"])
        try:
            snapshot = json.loads(stdout)
        except ValueError:
            continue
        if (code == 0 and snapshot.get("pid") != original_pid
                and ((snapshot.get("healthCheck") or {}).get("totalUnhealthyRestartCount") or 0) >= 1
                and ((snapshot.get("recovery") or {}).get("totalAutoRestartCount") or 0) >= 1):
            recovered = snapshot
            break
    ensure(recovered is not None, "pamd should replace a live but unhealthy master")
    eq(recovered["desiredStateCode"], 1, "recovered desiredStateCode")
    _ok(managed(["stop", "unhealthy-smoke"]), "pam stop")
    _ok(managed(["delete", "unhealthy-smoke"]), "pam delete")
    _ok(managed(["daemon", "stop"]), "pam daemon stop")


@test
def validates_and_reconciles_a_multi_application_pam_toml(context):
    require_vendor()
    root = lib.WORKSPACE["root"]
    state = temporary_path("ecosystem-state")
    manager = Manager(context, state)
    config = os.path.join(root, "pam-test-%d.toml" % os.getpid())
    context.defer(lambda: remove(config))
    template = """schema_version = 1

[applications.ecosystem-smoke]
kind_code = 1
script = "tests/fixtures/server.php"
workers = %d
cwd = "."
autostart = true
php_extensions = ["iconv", "pdo"]
memory_warning_bytes = %d
task_warning_count = %d
"""
    _write(config, template % (1, 1, 1))
    port = free_port()

    def managed(arguments):
        return manager.run(arguments, root, port)

    def describe():
        result = managed(["describe", "ecosystem-smoke", "--json"])
        return _json(result[1], result[2], "pam describe")

    _ok(_refused_or(managed(["config:check", config, "--json"]), "pam config:check"), "pam config:check")
    planned_create = _ok(managed(["plan", config, "--json"]), "pam plan")
    planned_create = _json(planned_create[1])
    eq(planned_create["modeCode"], 1, "plan modeCode")
    eq(planned_create["applied"], False, "plan applied")
    eq(planned_create["changeCount"], 1, "plan changeCount")
    with open(config, "rb") as handle:
        eq(planned_create["configurationSha256"], hashlib.sha256(handle.read()).hexdigest(), "configurationSha256")
    eq(planned_create["results"][0]["actionCode"], 1, "plan actionCode")
    ensure(not os.path.exists(state), "pam plan must not create manager state")

    applied = _ok(managed(["apply", config, "--json"]), "pam apply")
    converged = _ok(managed(["apply", config, "--json"]), "pam apply (converged)")
    applied = _json(applied[1])
    converged = _json(converged[1])
    eq(applied["results"][0]["actionCode"], 1, "apply actionCode")
    eq(applied["modeCode"], 2, "apply modeCode")
    eq(applied["applied"], True, "apply applied")
    eq(converged["results"][0]["actionCode"], 2, "converged actionCode")
    eq(converged["changeCount"], 0, "converged changeCount")
    monitored = _ok(managed(["monit", "--json"]), "pam monit")
    monitored = _json(monitored[1])
    eq(monitored["applications"][0]["resourceAlertStateCode"], 4, "monit resourceAlertStateCode")
    ensure(monitored["applications"][0]["resources"]["rssBytes"] > 0, "monit rssBytes")
    ensure(monitored["applications"][0]["resources"]["tasks"] > 0, "monit tasks")

    _write(config, template % (1, 1099511627776, 1000000))
    record_path = os.path.join(state, "applications", "ecosystem-smoke.json")
    with open(record_path, "rb") as handle:
        record_before_plan = handle.read()
    described_before_plan = describe()
    planned_update = _ok(managed(["plan", config, "--json"]), "pam plan (update)")
    eq(_json(planned_update[1])["results"][0]["actionCode"], 6, "planned update actionCode")
    with open(record_path, "rb") as handle:
        ensure(handle.read() == record_before_plan, "pam plan changed the application record")
    eq(describe()["pid"], described_before_plan["pid"], "pid after plan")

    updated = _ok(managed(["apply", config, "--json"]), "pam apply (update)")
    eq(_json(updated[1])["results"][0]["actionCode"], 6, "update actionCode")
    described = describe()
    eq(described["resourceAlertStateCode"], 1, "updated resourceAlertStateCode")
    eq(described["phpExtensions"], ["iconv", "pdo"], "updated phpExtensions")
    eq(described["phpExtensionIsolation"], True, "updated phpExtensionIsolation")
    eq(described["resourcePolicy"]["taskWarningCount"], 1000000, "updated taskWarningCount")

    _write(config, template % (2, 1099511627776, 1000000))
    planned_scale = managed(["plan", config, "--json"])
    eq(_json(planned_scale[1], planned_scale[2])["results"][0]["actionCode"], 3, "planned scale actionCode")
    still_running = describe()
    eq(still_running["pid"], described["pid"], "pid after scale plan")
    eq(still_running["workers"], 1, "workers after scale plan")

    with open(config) as handle:
        disabled = handle.read().replace("autostart = true", "autostart = false")
    _write(config, disabled)
    planned_stop = managed(["plan", config, "--json"])
    eq(_json(planned_stop[1], planned_stop[2])["results"][0]["actionCode"], 5, "planned stop actionCode")
    after_stop_plan = describe()
    eq(after_stop_plan["pid"], described["pid"], "pid after stop plan")
    eq(after_stop_plan["stateCode"], 1, "stateCode after stop plan")

    _ok(managed(["stop", "ecosystem-smoke", "--json"]), "pam stop")
    _ok(managed(["delete", "ecosystem-smoke", "--json"]), "pam delete")
    _ok(managed(["daemon", "stop"]), "pam daemon stop")


@test
def plans_and_safely_replaces_structural_ecosystem_drift(context):
    require_vendor()
    root = lib.WORKSPACE["root"]
    state = temporary_path("structural-ecosystem-state")
    manager = Manager(context, state)
    config = os.path.join(root, "pam-test-structural-%d.toml" % os.getpid())
    context.defer(lambda: remove(config))

    def write_config(script, arguments):
        _write(config, """schema_version = 1

[applications.structural-smoke]
kind_code = 1
script = %s
workers = 1
cwd = "."
autostart = true
arguments = %s
""" % (json.dumps(script), json.dumps(arguments, separators=(",", ":"))))

    port = free_port()

    def managed(arguments):
        return manager.run(arguments, root, port)

    def describe():
        result = managed(["describe", "structural-smoke", "--json"])
        return result, _json(result[1], result[2], "pam describe")

    write_config("tests/fixtures/server.php", [])
    _ok(_refused_or(managed(["apply", config, "--json"]), "pam apply"), "pam apply")
    _, before = describe()
    old_pid = before["pid"]
    old_identity = before["declarativeIdentitySha256"]
    eq(len(old_identity), 64, "declarativeIdentitySha256 length")

    write_config("tests/fixtures/server.php", ["--structural=v2"])
    record_path = os.path.join(state, "applications", "structural-smoke.json")
    with open(record_path, "rb") as handle:
        record_before_plan = handle.read()
    planned = _ok(managed(["plan", config, "--json"]), "pam plan")
    planned = _json(planned[1])
    eq(planned["results"][0]["actionCode"], 8, "planned actionCode")
    ensure(planned["results"][0].get("structuralIdentitySha256") != old_identity, "structural identity unchanged")
    with open(record_path, "rb") as handle:
        ensure(handle.read() == record_before_plan, "pam plan changed the application record")
    eq(describe()[1]["pid"], old_pid, "pid after plan")

    write_config("tests/fixtures/syntax-error.php", [])
    code, _, stderr = managed(["apply", config, "--json"])
    ensure(code != 0, "apply of a broken script must fail")
    ensure("previous definition was restored" in text(stderr), text(stderr))
    result, restored = describe()
    _ok(result, "pam describe after the failed apply")
    eq(restored["stateCode"], 1, "restored stateCode")
    eq(restored["declarativeIdentitySha256"], old_identity, "restored identity")
    ensure("server.php" in _json_compact(_load(record_path).get("command")), "restored record command")

    write_config("tests/fixtures/server.php", ["--structural=v2"])
    replaced = _ok(managed(["apply", config, "--json"]), "pam apply (structural)")
    eq(_json(replaced[1])["results"][0]["actionCode"], 8, "replaced actionCode")
    converged = managed(["plan", config, "--json"])
    eq(_json(converged[1], converged[2])["results"][0]["actionCode"], 2, "converged actionCode")
    _ok(managed(["stop", "structural-smoke"]), "pam stop")
    _ok(managed(["delete", "structural-smoke"]), "pam delete")
    _ok(managed(["daemon", "stop"]), "pam daemon stop")


@test
def deploys_idempotently_and_rolls_back_to_a_healthy_release(context):
    require_vendor()
    root = temporary_path("deploy-releases")
    context.defer(lambda: remove(root))
    release_one = os.path.join(root, "release-1")
    release_two = os.path.join(root, "release-2")
    os.makedirs(release_one)
    os.makedirs(release_two)
    autoload = os.path.join(lib.WORKSPACE["root"], "compat", "composer-smoke", "vendor", "autoload.php")
    with open(fixture("server.php")) as handle:
        source = handle.read().replace("__DIR__ . '/../../compat/composer-smoke/vendor/autoload.php'",
                                       "'%s'" % autoload)
    _write(os.path.join(release_one, "server.php"), source)
    _write(os.path.join(release_two, "server.php"), source)
    state = os.path.join(root, "state")
    manager = Manager(context, state)
    port = free_port()
    _ok(_refused_or(manager.run(["up", "server.php", "--name", "deploy-smoke", "--workers", "1", "--json"],
                                release_one, port), "pam up"), "pam up")
    deployed = _ok(_refused_or(manager.run(["deploy", "deploy-smoke", release_two, "--json"], root, port),
                               "pam deploy"), "pam deploy")
    unchanged = manager.run(["deploy", "deploy-smoke", release_two, "--json"], root, port)
    history = manager.run(["deploy:history", "deploy-smoke", "--json"], root, port)
    rolled_back = manager.run(["rollback", "deploy-smoke", "--json"], root, port)
    _ok(unchanged, "pam deploy (unchanged)")
    _ok(history, "pam deploy:history")
    _ok(rolled_back, "pam rollback")
    eq(_json(deployed[1])["actionCode"], 1, "deploy actionCode")
    eq(_json(unchanged[1])["actionCode"], 3, "unchanged actionCode")
    eq(len(_json(history[1])["entries"]), 2, "deploy:history entries")
    rolled = _json(rolled_back[1])
    eq(rolled["actionCode"], 2, "rollback actionCode")
    eq(rolled["releaseDirectory"], release_one, "rollback releaseDirectory")
    _ok(manager.run(["stop", "deploy-smoke"], root, port), "pam stop")
    _ok(manager.run(["delete", "deploy-smoke"], root, port), "pam delete")
    _ok(manager.run(["daemon", "stop"], root, port), "pam daemon stop")


# --------------------------------------------------------------------------
# Release traffic


@test
def shifts_aborts_and_promotes_weighted_release_traffic(context):
    stable = FixedHttpServer(context, "stable")
    candidate_server = FixedHttpServer(context, "candidate")
    ingress_port = free_port()
    root = lib.WORKSPACE["root"]
    state = temporary_path("traffic-state")
    manager = Manager(context, state)

    def managed(arguments):
        return manager.run(arguments, root, ingress_port)

    started = managed(["traffic:start", "edge-smoke", "--listen", "127.0.0.1:%d" % ingress_port, "--stable",
                       "127.0.0.1:%d" % stable.port, "--candidate", "127.0.0.1:%d" % candidate_server.port,
                       "--weight-bps", "5000", "--json"])
    _ok(_refused_or(started, "pam traffic:start"), "pam traffic:start")
    stable_seen = candidate_seen = False
    for index in range(100):
        response = _traffic_request(ingress_port, str(index))
        stable_seen |= response.endswith("stable")
        candidate_seen |= response.endswith("candidate")
    ensure(stable_seen and candidate_seen, "a 50%% split must reach both (stable=%s candidate=%s)"
           % (stable_seen, candidate_seen))
    time.sleep(0.6)
    status = _ok(managed(["traffic:status", "edge-smoke", "--json"]), "pam traffic:status")
    status = _json(status[1])
    eq(status["rolloutPhaseCode"], 2, "rolloutPhaseCode")
    eq(status["metrics"]["generation"], status["generation"], "metrics.generation")
    eq(status["metrics"]["stableRequests"] + status["metrics"]["candidateRequests"], 100, "requests counted")

    _ok(managed(["traffic:abort", "edge-smoke", "--json"]), "pam traffic:abort")
    time.sleep(0.3)
    for index in range(10):
        response = _traffic_request(ingress_port, str(index))
        ensure(response.endswith("stable"), "after abort request %d: %s" % (index, response[-200:]))

    candidate = "127.0.0.1:%d" % candidate_server.port
    _ok(managed(["traffic:set", "edge-smoke", "--candidate", candidate, "--weight-bps", "10000",
                 "--deadline-seconds", "1", "--json"]), "pam traffic:set (deadline 1)")
    time.sleep(0.3)
    response = _traffic_request(ingress_port, "deadline")
    ensure(response.endswith("candidate"), "full shift: %s" % response[-200:])
    time.sleep(0.9)
    expired = _ok(managed(["traffic:evaluate", "edge-smoke", "--min-candidate-requests", "1",
                           "--max-candidate-error-bps", "0", "--json"]), "pam traffic:evaluate (expired)")
    eq(_json(expired[1])["decisionCode"], 4, "expired decisionCode")
    _ok(managed(["traffic:set", "edge-smoke", "--candidate", candidate, "--weight-bps", "10000",
                 "--deadline-seconds", "300", "--json"]), "pam traffic:set (deadline 300)")
    time.sleep(0.3)
    for index in range(10):
        response = _traffic_request(ingress_port, "gate-%d" % index)
        ensure(response.endswith("candidate"), "gate-%d: %s" % (index, response[-200:]))
    time.sleep(0.6)
    code, stdout, stderr = managed(["traffic:evaluate", "edge-smoke", "--min-candidate-requests", "100",
                                    "--max-candidate-error-bps", "0", "--json"])
    eq(code, 1, "pending evaluate exit code (stderr=%s)" % text(stderr))
    eq(_json(stdout, stderr)["decisionCode"], 1, "pending decisionCode")
    promoted = _ok(managed(["traffic:evaluate", "edge-smoke", "--min-candidate-requests", "10",
                            "--max-candidate-error-bps", "0", "--json"]), "pam traffic:evaluate (promote)")
    eq(_json(promoted[1])["decisionCode"], 2, "promoted decisionCode")
    time.sleep(0.3)
    response = _traffic_request(ingress_port, "after")
    ensure(response.endswith("candidate"), "after promotion: %s" % response[-200:])
    status = managed(["traffic:status", "edge-smoke", "--json"])
    status = _json(status[1], status[2])
    eq(status["rolloutPhaseCode"], 3, "promoted rolloutPhaseCode")
    eq(status["lastRolloutDecisionCode"], 2, "lastRolloutDecisionCode")
    _ok(managed(["traffic:stop", "edge-smoke"]), "pam traffic:stop")
    _ok(managed(["daemon", "stop"]), "pam daemon stop")


@test
def terminates_tls_for_release_traffic_without_exposing_key_paths(context):
    for tool in ("openssl", "curl"):
        if shutil.which(tool) is None:
            raise Skip("%s is not installed (the Rust test required it)" % tool)
    stable = FixedHttpServer(context, "secure-stable")
    ingress_port = free_port()
    root = lib.WORKSPACE["root"]
    state = temporary_path("traffic-tls-state")
    manager = Manager(context, state)
    identity = temporary_path("traffic-tls-identity")
    context.defer(lambda: remove(identity))
    os.makedirs(identity)
    certificate = os.path.join(identity, "certificate.pem")
    private_key = os.path.join(identity, "private-key.pem")
    generated = subprocess.run(
        ["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-keyout", private_key, "-out", certificate,
         "-subj", "/CN=localhost", "-addext", "subjectAltName=DNS:localhost", "-addext",
         "basicConstraints=critical,CA:FALSE", "-days", "1"],
        stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=60,
    )
    ensure(generated.returncode == 0, "openssl req failed")
    started = manager.run(["traffic:start", "secure-edge", "--listen", "127.0.0.1:%d" % ingress_port, "--stable",
                           "127.0.0.1:%d" % stable.port, "--tls-cert", certificate, "--tls-key", private_key,
                           "--json"], root, ingress_port)
    _ok(_refused_or(started, "pam traffic:start --tls-cert"), "pam traffic:start --tls-cert")
    eq(_json(started[1])["tlsEnabled"], True, "tlsEnabled")
    ensure(private_key not in text(started[1]), "traffic:start leaks the key path")
    response = subprocess.run(
        ["curl", "--silent", "--show-error", "--fail", "--cacert", certificate,
         "https://localhost:%d/tls" % ingress_port],
        stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=60,
    )
    ensure(response.returncode == 0, "curl: %s" % text(response.stderr))
    eq(text(response.stdout), "secure-stable", "curl body")
    _ok(manager.run(["traffic:stop", "secure-edge"], root, ingress_port), "pam traffic:stop")
    _ok(manager.run(["daemon", "stop"], root, ingress_port), "pam daemon stop")
