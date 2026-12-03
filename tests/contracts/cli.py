"""Ports of tests/cli.rs (command-line behaviour of the pam binary)."""

import json
import os
import shutil
import signal
import stat

from lib import (c_core_refused, ensure, eq, fixture, remove, run_pam, serde_compact, sha256_hex, temporary_path,
                 test, text)


def _start_rejected(context, env, address):
    code, stdout, stderr = run_pam(
        ["start", fixture("hello.php"), "--admin-address", address], env=env, timeout=30
    )
    ensure(code != 0, "pam start --admin-address %s must fail before startup (stdout=%s)" % (address, text(stdout)))
    return text(stderr)


@test
def rejects_unauthenticated_public_control_planes_before_startup(context):
    stderr = _start_rejected(context, {"PAM_ADMIN_TOKEN": None, "PAM_ADMIN_TOKEN_FILE": None}, "0.0.0.0:3010")
    ensure("non-loopback" in stderr, stderr)
    ensure("PAM_ADMIN_TOKEN" in stderr, stderr)


@test
def rejects_weak_control_plane_tokens_before_startup(context):
    stderr = _start_rejected(context, {"PAM_ADMIN_TOKEN": "too-short", "PAM_ADMIN_TOKEN_FILE": None}, "127.0.0.1:3010")
    ensure("32 to 256" in stderr, stderr)


@test
def rejects_ambiguous_control_plane_token_sources(context):
    path = temporary_path("admin-token-source")
    context.defer(lambda: remove(path))
    with open(path, "w") as handle:
        handle.write("0123456789abcdef0123456789abcdef\n")
    stderr = _start_rejected(
        context,
        {"PAM_ADMIN_TOKEN": "0123456789abcdef0123456789abcdef", "PAM_ADMIN_TOKEN_FILE": path},
        "127.0.0.1:3010",
    )
    ensure("set only one" in stderr, stderr)


@test
def production_build_rejects_symlinks_outside_the_project(context):
    project = temporary_path("build-symlink-project")
    bundle = temporary_path("build-symlink-bundle")
    outside = temporary_path("build-symlink-secret")
    for path in (project, bundle, outside):
        context.defer(lambda path=path: remove(path))
    os.mkdir(project)
    shutil.copy(fixture("hello.php"), os.path.join(project, "index.php"))
    with open(outside, "w") as handle:
        handle.write("must-not-be-bundled")
    os.symlink(outside, os.path.join(project, "secret.txt"))
    code, _, stderr = run_pam(["build", project, "--output", bundle], timeout=120)
    ensure(code != 0, "pam build must fail on a symlink that escapes the project")
    ensure("symlink escapes the project" in text(stderr), text(stderr))
    # The secret never lands in the bundle.
    for directory, _, files in os.walk(bundle):
        for name in files:
            path = os.path.join(directory, name)
            if os.path.isfile(path) and not os.path.islink(path):
                with open(path, "rb") as handle:
                    ensure(b"must-not-be-bundled" not in handle.read(), "%s holds the secret" % path)


def _pam_processes_with(marker):
    """PIDs of processes whose environment carries `marker` (a temp dir this
    test created): only processes started for this test can match."""
    pids = []
    needle = marker.encode()
    for entry in os.listdir("/proc"):
        if not entry.isdigit() or int(entry) == os.getpid():
            continue
        try:
            with open("/proc/%s/comm" % entry) as handle:
                if handle.read().strip() != "pam":
                    continue
            with open("/proc/%s/environ" % entry, "rb") as handle:
                if needle in handle.read():
                    pids.append(int(entry))
        except OSError:
            continue
    return pids


@test
def creates_a_bounded_redacted_support_report_without_persisting_by_default(context):
    target = fixture("hello.php")
    code, stdout, stderr = run_pam(["support", target])
    ensure(code == 0, text(stderr))
    ensure(len(stdout) < 256 * 1024, "report is %d bytes" % len(stdout))
    report = json.loads(stdout)
    eq(report.get("schemaVersion"), 1, "schemaVersion")
    eq(report.get("resultCode"), 1, "resultCode")
    eq(report.get("surfaceCode"), 1, "surfaceCode")
    privacy = report.get("privacy") or {}
    eq(privacy.get("redactionCode"), 1, "privacy.redactionCode")
    for name in ("includesEnvironment", "includesFileContents", "includesNetworkData", "includesProcessMetadata",
                 "includesLogContents"):
        eq(privacy.get(name), False, "privacy." + name)
    eq((report.get("diagnostics") or {}).get("target"), "$PROJECT", "diagnostics.target")
    ensure(target not in text(stdout), "the report leaks the target path")
    eq(report.get("diagnosticsSha256"), sha256_hex(serde_compact(report["diagnostics"])), "diagnosticsSha256")

    root = temporary_path("support-manager")
    state = os.path.join(root, "state")
    runtime = os.path.join(root, "runtime")

    def cleanup():
        run_pam(["daemon", "stop"], env={"PAM_MANAGER_STATE_DIR": state, "PAM_MANAGER_RUNTIME_DIR": runtime})
        for pid in _pam_processes_with(root):
            try:
                os.kill(pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
        remove(root)

    context.defer(cleanup)
    env = {"PAM_MANAGER_STATE_DIR": state, "PAM_MANAGER_RUNTIME_DIR": runtime}
    code, stdout, stderr = run_pam(["support", target, "--manager"], env=env)
    ensure(code == 0, "pam support --manager exited %d: %s" % (code, text(stderr)))
    manager_report = json.loads(stdout)
    eq(manager_report["privacy"].get("includesProcessMetadata"), True, "manager privacy.includesProcessMetadata")
    eq(manager_report["privacy"].get("includesLogContents"), False, "manager privacy.includesLogContents")
    eq(manager_report["manager"].get("schemaVersion"), 1, "manager.schemaVersion")
    eq(len(manager_report["manager"]["applications"]), 0, "manager.applications")
    eq(manager_report.get("managerSha256"), sha256_hex(serde_compact(manager_report["manager"])), "managerSha256")
    code, _, stderr = run_pam(["daemon", "stop"], env=env)
    ensure(code == 0, "pam daemon stop exited %d: %s" % (code, text(stderr)))


@test
def support_report_writes_once_and_refuses_to_overwrite(context):
    directory = temporary_path("support-output")
    context.defer(lambda: remove(directory))
    os.makedirs(directory)
    output = os.path.join(directory, "report.json")
    target = fixture("hello.php")
    code, _, stderr = run_pam(["support", target, "--output", output])
    ensure(code == 0, text(stderr))
    ensure(os.path.isfile(output), "report not written")
    eq(stat.S_IMODE(os.stat(output).st_mode), 0o600, "report mode")
    with open(output, "rb") as handle:
        original = handle.read()
    code, _, stderr = run_pam(["support", target, "--output", output])
    ensure(code != 0, "a second write must fail")
    ensure("cannot create new support report" in text(stderr), text(stderr))
    with open(output, "rb") as handle:
        eq(handle.read() == original, True, "the report was overwritten")


@test
def treats_an_explicit_zero_exit_as_success(context):
    code, stdout, stderr = run_pam([fixture("exit-zero.php")])
    ensure(code == 0, "exit code %d stdout=%s stderr=%s" % (code, text(stdout), text(stderr)))


@test
def executes_a_php_script_given_with_dash_f(context):
    script = temporary_path("dash-f.php")
    context.defer(lambda: remove(script))
    with open(script, "w") as handle:
        handle.write("<?php echo 'via -f|', $argv[1] ?? '';")
    _, stdout, stderr = run_pam(["-d", "precision=5", "-f", script, "arg"])
    eq(text(stdout), "via -f|arg", "stdout (stderr=%s)" % text(stderr))


@test
def accepts_php_cli_ini_options_for_composer_tool_workers(context):
    ini = temporary_path("tool-worker.ini")
    context.defer(lambda: remove(ini))
    with open(ini, "w") as handle:
        handle.write("precision=7\n")
    code, stdout, stderr = run_pam(
        ["-c", ini, "-d", "memory_limit=256M", "-r", "echo ini_get('precision'), '|', ini_get('memory_limit');"]
    )
    ensure(code == 0, text(stderr))
    lines = text(stdout).splitlines()
    eq(lines[-1] if lines else None, "7|256M", "last stdout line")


@test
def defaults_date_timezone_to_the_system_zone(context):
    def timezone(zone, extra=()):
        code, stdout, stderr = run_pam(
            ["-n"] + list(extra) + ["-r", "echo ini_get('date.timezone');"], env={"TZ": zone}
        )
        ensure(code == 0, text(stderr))
        return text(stdout)

    eq(timezone("America/Sao_Paulo"), "America/Sao_Paulo", "TZ=America/Sao_Paulo")
    eq(timezone(":Europe/Lisbon"), "Europe/Lisbon", "TZ=:Europe/Lisbon")
    eq(timezone("America/Sao_Paulo", ["-d", "date.timezone=UTC"]), "UTC", "-d date.timezone=UTC")
    value = timezone("../../etc/passwd")
    ensure(value != "../../etc/passwd", "TZ=../../etc/passwd reached date.timezone")


@test
def main_script_is_the_first_included_file_after_composer_preload(context):
    project = temporary_path("primary-script-first")
    context.defer(lambda: remove(project))
    runner = os.path.join(project, "vendor", "phpunit", "phpunit")
    os.makedirs(runner)
    files = {
        "composer.json": "{}",
        "vendor/autoload.php": "<?php require_once __DIR__ . '/loaded.php';",
        "vendor/loaded.php": "<?php",
    }
    report = "<?php echo json_encode(array_map('basename', get_included_files())), \"\\n\";"
    files["main.php"] = report
    files["vendor/phpunit/phpunit/phpunit"] = "#!/usr/bin/env php\n" + report
    for name, content in files.items():
        with open(os.path.join(project, name), "w") as handle:
            handle.write(content)

    code, stdout, stderr = run_pam(["main.php"], cwd=project)
    ensure(code == 0, text(stderr))
    eq(text(stdout).strip(), '["main.php","autoload.php","loaded.php"]', "pam main.php")

    code, stdout, stderr = run_pam(["test", ".", "--phpunit"], cwd=project, timeout=120)
    ensure(code == 0, "pam test . --phpunit exited %d: %s" % (code, text(stderr)))
    eq(text(stdout).strip(), '["phpunit","autoload.php","loaded.php"]', "pam test . --phpunit")


@test
def dispatch_protocol_errors_answer_500_instead_of_throwing_past_the_engine(context):
    code, stdout, stderr = run_pam([fixture("dispatch_protocol_errors.php")])
    ensure(code == 0, "exit %d: %s%s" % (code, text(stdout), text(stderr)))
    eq(text(stdout).strip(), '{"empty-id":500,"unknown-resume":500}', "stdout")


@test
def a_reused_fiber_stack_keeps_its_guard_page_and_stack_limit(context):
    for pool in ("1", "0"):
        code, stdout, stderr = run_pam([fixture("fiber_stack_overflow.php")], env={"PAM_FIBER_STACK_POOL": pool})
        output = text(stdout)
        ensure(code == 0, "pool=%s exit %d: %s%s" % (pool, code, output, text(stderr)))
        # Builds with sanitizers leave the pool out; then nothing is reused.
        reuses = "reuses=1" if pool == "1" and "reuses=0" not in output else "reuses=0"
        eq(output.strip(), "%s guarded=1\nstopped" % reuses, "pool=%s" % pool)
