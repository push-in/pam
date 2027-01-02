"""Ports of tests/cli.rs (command-line behaviour of the pam binary)."""

import json
import os
import re
import shutil
import signal
import stat
import subprocess
import sys

from lib import (Proc, Skip, c_core_refused, ensure, eq, fixture, free_port, get, remove, run_pam, serde_compact,
                 sha256_hex, temporary_path, test, text)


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
def runtime_clients_keep_credentials_out_of_exception_traces(context):
    # #350 (CWE-532): with zend.exception_ignore_args=0 (the engine default),
    # error reporters and debug pages read getTrace()'s arguments. A failed
    # Pam\Http\Client call must not put the URL (token in the path or the
    # query), the headers or the body there, nor the Redis, NATS and PDO pool
    # constructors their passwords and tokens. #848: an exception a handler
    # creates must not carry the headers, cookies, query and body of the
    # request (embedder and native dispatch) or a WebSocket payload in
    # the runtime frames that dispatched it.
    code, stdout, stderr = run_pam([fixture("sensitive-trace.php")])
    ensure(code == 0, "exit %d stdout=%s stderr=%s" % (code, text(stdout), text(stderr)))
    report = json.loads(text(stdout).strip().splitlines()[-1])
    for name, case in sorted(report["cases"].items()):
        ensure(case["class"] != "none", "%s: the call was expected to fail" % name)
        eq(case["leaked"], [], "%s: secrets in getTrace() (frames %s)" % (name, case["frames"]))
        ensure(case["redacted"] > 0, "%s: no SensitiveParameterValue in the frames" % name)
    eq(report["unmarked"], [], "credential parameters without #[\\SensitiveParameter]")

@test
def executes_a_php_script_given_with_dash_f(context):
    script = temporary_path("dash-f.php")
    context.defer(lambda: remove(script))
    with open(script, "w") as handle:
        handle.write("<?php echo 'via -f|', $argv[1] ?? '';")
    _, stdout, stderr = run_pam(["-d", "precision=5", "-f", script, "arg"])
    eq(text(stdout), "via -f|arg", "stdout (stderr=%s)" % text(stderr))


_ARGV_PROBE = "echo json_encode([$argv, $argc, $_SERVER['argv'], $_SERVER['argc']]);"


@test
def passes_arguments_like_php_cli(context):
    """`-r`, `-f` and stdin take `--` and name `$argv[0]` as php-cli does (#357)."""
    directory = _temp_dir(context, "php-cli-argv")
    os.makedirs(directory)
    script = os.path.join(directory, "argv.php")
    _write(script, "<?php " + _ARGV_PROBE)
    cases = [
        (["-r", _ARGV_PROBE, "--", "a", "b"], None, ["Standard input code", "a", "b"]),
        (["-r", _ARGV_PROBE, "a", "b"], None, ["Standard input code", "a", "b"]),
        (["-r", _ARGV_PROBE, "--", "-x", "--", "a"], None, ["Standard input code", "-x", "--", "a"]),
        (["-n", "-d", "precision=5", "-r", _ARGV_PROBE, "--", "a"], None, ["Standard input code", "a"]),
        (["-f", script, "--", "a"], None, [script, "a"]),
        ([script, "--", "a"], None, [script, "--", "a"]),
        (["--", "a", "-b"], "<?php " + _ARGV_PROBE, None),
    ]
    php = shutil.which("php")
    for arguments, stdin, expected in cases:
        code, stdout, stderr = run_pam(arguments, cwd=directory, stdin=stdin)
        _ok(code, stdout, stderr, " ".join(arguments[-4:]))
        argv, argc, server_argv, server_argc = _json(text(stdout), " ".join(arguments))
        eq(server_argv, argv, "$_SERVER['argv'] for %r" % arguments)
        eq(server_argc, argc, "$_SERVER['argc'] for %r" % arguments)
        eq(argc, len(argv), "$argc for %r" % arguments)
        if expected is None:  # stdin is staged in a private file: only the arguments are php-cli's
            eq(argv[1:], ["a", "-b"], "$argv for %r" % arguments)
        else:
            eq(argv, expected, "$argv for %r" % arguments)
        if php is not None and stdin is None:
            reference = subprocess.run([php] + arguments, cwd=directory, stdin=subprocess.DEVNULL,
                                       capture_output=True, timeout=60)
            if reference.returncode == 0:  # the system php may lack an -n/-d setting; then only the fixed value
                eq(argv, _json(text(reference.stdout), "php " + " ".join(arguments))[0], "php-cli $argv for %r"
                   % arguments)

    code, stdout, stderr = run_pam(["-r", "echo \\Fixture\\Greeter::message();"], cwd=fixture("composer-app"))
    _ok(code, stdout, stderr, "-r inside a Composer project")
    eq(text(stdout), "Composer autoload works", "-r keeps the Composer autoload of the current directory")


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
def accepts_php_cli_long_ini_options(context):
    # Symfony Flex runs its auto-scripts (cache:clear) with --php-ini=<php_ini_loaded_file()> (#1135).
    ini = _temp_dir(context, "long-options.ini")
    _write(ini, "precision=7\n")
    probe = "echo ini_get('precision'), '|', ini_get('memory_limit');"
    for arguments, expected, label in (
        (["--php-ini=" + ini, "-r", probe], "7|", "--php-ini=<file>"),
        (["--php-ini", ini, "-r", probe], "7|", "--php-ini <file>"),
        (["-c" + ini, "-r", probe], "7|", "-c<file>"),
        (["--php-ini=" + ini, "--define=memory_limit=77M", "-r", probe], "7|77M", "--define=<directive>"),
        (["--php-ini=" + ini, "--define", "memory_limit=78M", "-r", probe], "7|78M", "--define <directive>"),
        (["-c", ini, "-dmemory_limit=79M", "-r", probe], "7|79M", "-d<directive>"),
    ):
        code, stdout, stderr = run_pam(arguments)
        _ok(code, stdout, stderr, label)
        lines = text(stdout).splitlines()
        ensure(lines and lines[-1].startswith(expected), "%s: %r" % (label, text(stdout)))

    code, stdout, stderr = run_pam(
        ["--no-php-ini", "-r", "echo php_ini_loaded_file() === false ? 'none' : 'loaded';"], env={"PHPRC": ini}
    )
    _ok(code, stdout, stderr, "--no-php-ini")
    eq(text(stdout), "none", "--no-php-ini ignores PHPRC like -n")

    script = _temp_dir(context, "long-options-script.php")
    _write(script, "<?php echo ini_get('precision'), '|', $argv[1];\n")
    code, stdout, stderr = run_pam(["--php-ini=" + ini, script, "--php-ini=x"])
    _ok(code, stdout, stderr, "--php-ini=<file> script.php")
    eq(text(stdout), "7|--php-ini=x", "flags after the script stay the script's arguments")

    for arguments, message in (
        (["--php-ini"], "--php-ini requires a php.ini path"),
        (["--php-ini="], "invalid --php-ini php.ini path"),
        (["--php-ini=a\nb", "-r", "echo 1;"], "invalid --php-ini php.ini path"),
        (["-c"], "-c requires a php.ini path"),
        (["--define"], "--define requires name=value"),
        (["--define=", "-r", "echo 1;"], "invalid -d directive"),
    ):
        code, stdout, stderr = run_pam(arguments)
        ensure(code not in (0, None) and code < 128, "%r exit code %r" % (arguments, code))
        ensure(message in text(stderr), "%r stderr: %r" % (arguments, text(stderr)))

    # A long name only matches when "=" follows it: lookalikes are not engine flags.
    for arguments in (["--php-inix=" + ini, "-r", probe], ["--definex=memory_limit=80M", "-r", probe]):
        code, stdout, stderr = run_pam(arguments)
        ensure(code not in (0, None) and code < 128, "%r exit code %r" % (arguments, code))
        ensure("cannot open " + arguments[0] in text(stderr), "%r stderr: %r" % (arguments, text(stderr)))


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

    # A runner inside vendor/ bootstraps itself, as under php-cli: no preload (#1019).
    code, stdout, stderr = run_pam(["test", ".", "--phpunit"], cwd=project, timeout=120)
    ensure(code == 0, "pam test . --phpunit exited %d: %s" % (code, text(stderr)))
    eq(text(stdout).strip(), '["phpunit"]', "pam test . --phpunit")


RUNTIME_LAZY_PROBE = r"""<?php
$map = (new ReflectionClassConstant(Pam\Internal\LazyRuntime::class, 'MODULES'))->getValue();
$declared = static fn (string $name): bool => class_exists($name, false) || interface_exists($name, false);
$report = ['declaredAtBoot' => array_values(array_filter(array_keys($map), $declared))];
$before = array_merge(get_declared_classes(), get_declared_interfaces());
// Autoload is case-insensitive, as class names are.
$report['upperCase'] = class_exists('\\PAM\\REDIS\\CLIENT');
foreach (array_unique($map) as $class => $module) {
    $declared($class) || class_exists($class) || interface_exists($class);
}
$new = array_diff(array_merge(get_declared_classes(), get_declared_interfaces()), $before);
$report['notInMap'] = array_values(array_filter(
    $new,
    static fn (string $name): bool => str_starts_with($name, 'Pam\\') && !isset($map[strtolower($name)]),
));
$report['missing'] = array_values(array_filter(array_keys($map), static fn (string $name): bool => !$declared($name)));
$report['wrongModule'] = array_values(array_filter(
    array_keys($map),
    static fn (string $name): bool => basename((new ReflectionClass($name))->getFileName()) !== $map[$name],
));
$report['included'] = array_values(array_intersect(array_map('basename', get_included_files()), $map));
echo json_encode($report), "\n";
"""


@test
def runtime_class_modules_load_on_first_use_and_stay_out_of_included_files(context):
    # The runtime modules that only declare classes are required by the
    # runtime's autoloader on first use, not at boot; every class they declare
    # is in its map, and get_included_files() never lists them, as for the
    # modules required at boot (tools re-include the listed files).
    script = temporary_path("runtime-lazy.php")
    with open(script, "w") as handle:
        handle.write(RUNTIME_LAZY_PROBE)
    context.defer(lambda: remove(script))
    code, stdout, stderr = run_pam([script], timeout=30)
    eq(code, 0, "exit status: %r" % text(stderr))
    eq(
        json.loads(text(stdout)),
        {"declaredAtBoot": [], "upperCase": True, "notInMap": [], "missing": [], "wrongModule": [], "included": []},
        "lazy runtime report",
    )


def _planted_autoload_tree(context, name):
    """root/{composer.json,vendor/autoload.php} and root/scratch/test.php,
    all ours and in our own group, written by nobody else (0755/0644)."""
    root = temporary_path(name)
    context.defer(lambda: remove(root))
    os.makedirs(os.path.join(root, "vendor"))
    os.makedirs(os.path.join(root, "scratch"))
    files = {
        "composer.json": "{}",
        "vendor/autoload.php": "<?php fwrite(STDERR, \"PLANTED\\n\");",
        "scratch/test.php": "<?php echo in_array('autoload.php', array_map('basename', get_included_files())) "
                            "? 'preloaded' : 'not preloaded', \"\\n\";",
    }
    for entry, content in files.items():
        path = os.path.join(root, entry)
        with open(path, "w") as handle:
            handle.write(content)
        os.chmod(path, 0o644)
    for directory in (root, os.path.join(root, "vendor"), os.path.join(root, "scratch")):
        os.chown(directory, -1, os.getegid())
        os.chmod(directory, 0o755)
    return root


REFUSED_PRELOAD = re.compile(r"^pam: not preloading the Composer autoload of (\S+): (\S+) (.+) \(require "
                             r"vendor/autoload\.php in the script; or fix the owner or permissions, or add it to "
                             r"PAM_TRUSTED_DIRS\)$", re.M)


def _preloads(root, script="scratch/test.php", env=None, refused=None):
    """Whether the autoload of the tree ran. When it did not, stderr says why:
    `refused` is (project, path, reason) of that line, relative to root."""
    code, stdout, stderr = run_pam([os.path.join(root, script)], env={"PAM_TRUSTED_DIRS": None, **(env or {})})
    ensure(code == 0, "exit %d: %s" % (code, text(stderr)))
    preloaded = text(stdout).strip() == "preloaded"
    eq("PLANTED" in text(stderr), preloaded, "autoload output matches the included files")
    lines = REFUSED_PRELOAD.findall(text(stderr))
    if preloaded:
        eq(lines, [], "no refusal when the autoload runs")
    elif refused is not None:
        project, path, reason = refused
        eq(lines, [(os.path.join(root, project).rstrip("/"), os.path.join(root, path).rstrip("/"), reason)],
           "the refusal on stderr")
    return preloaded


@test
def composer_preload_skips_an_autoload_another_user_could_have_written(context):
    """`pam <script>` preloads the nearest vendor/autoload.php above the
    script. It must not run one from a directory other users can write
    (/tmp, /dev/shm, a shared checkout), as `php <script>` would not (#1132)."""
    def chmod(*entries):
        def apply(root):
            for entry, mode in entries:
                os.chmod(os.path.join(root, entry), mode)
        return apply

    def vendor_dir_elsewhere(mode):
        def apply(root):
            shared = os.path.join(root, "shared")
            os.makedirs(shared)
            os.rename(os.path.join(root, "vendor"), os.path.join(shared, "vendor"))
            os.chmod(shared, mode)
            with open(os.path.join(root, "composer.json"), "w") as handle:
                json.dump({"config": {"vendor-dir": os.path.join(shared, "vendor")}}, handle)
        return apply

    others = "is writable by other users"
    for name, setup, refused in (
        ("0755 tree", chmod(), None),
        ("group-writable, our own group (umask 002)", chmod(("", 0o775), ("vendor", 0o775)), None),
        ("other-writable directory above the script", chmod(("", 0o777)), ("", "", others)),
        ("sticky directory above the script (/tmp)", chmod(("", 0o1777)), ("", "", others)),
        ("other-writable directory between", chmod(("", 0o755), ("scratch", 0o777)), ("", "scratch", others)),
        ("other-writable vendor directory", chmod(("vendor", 0o777)), ("", "vendor", others)),
        ("other-writable autoload.php", chmod(("vendor/autoload.php", 0o666)), ("", "vendor/autoload.php", others)),
        ("other-writable composer.json", chmod(("composer.json", 0o666)), ("", "composer.json", others)),
        ("absolute vendor-dir in a 0755 directory", vendor_dir_elsewhere(0o755), None),
        ("absolute vendor-dir in an other-writable directory", vendor_dir_elsewhere(0o777), ("", "shared", others)),
    ):
        root = _planted_autoload_tree(context, "planted-autoload")
        setup(root)
        eq(_preloads(root, refused=refused), refused is None, name)

    root = _planted_autoload_tree(context, "planted-autoload-beside")
    os.rename(os.path.join(root, "composer.json"), os.path.join(root, "scratch", "composer.json"))
    os.rename(os.path.join(root, "vendor"), os.path.join(root, "scratch", "vendor"))
    eq(_preloads(root), True, "composer.json beside the script")
    os.chmod(os.path.join(root, "scratch"), 0o777)
    eq(_preloads(root, refused=("scratch", "scratch", others)), False,
       "composer.json beside the script, other-writable directory")

    # nothing to say without a composer.json: a script under /tmp, say
    root = _planted_autoload_tree(context, "planted-autoload-none")
    os.remove(os.path.join(root, "composer.json"))
    os.chmod(os.path.join(root, "scratch"), 0o777)
    code, stdout, stderr = run_pam([os.path.join(root, "scratch/test.php")])
    eq((code, text(stdout).strip(), REFUSED_PRELOAD.findall(text(stderr))), (0, "not preloaded", []),
       "no composer.json at or above the directory where the walk stops")


@test
def tool_and_symfony_runtime_probes_keep_the_preload_ownership_check(context):
    """run_script asks three things of the autoload above a script: whether
    the script is a tool (in the vendor-dir, or a phar: #1019), whether it is
    a symfony/runtime front controller (#1117), and whether the autoload is
    safe to preload (#1132). A tool skips the preload in a symfony/runtime
    project too, and a refused autoload is reported once, whatever the script."""
    def symfony_tree(mode):
        root = _planted_autoload_tree(context, "tool-symfony-runtime")
        os.makedirs(os.path.join(root, "vendor", "bin"))
        os.chown(os.path.join(root, "vendor", "bin"), -1, os.getegid())
        os.chmod(os.path.join(root, "vendor", "bin"), 0o755)
        with open(os.path.join(root, "scratch", "test.php")) as handle:
            report = handle.read()
        for entry, content in (
            ("vendor/autoload_runtime.php", "<?php fwrite(STDERR, \"PLANTED RUNTIME\\n\");"),
            ("vendor/bin/tool", "#!/usr/bin/env php\n" + report),
            ("scratch/tool.phar", report),
        ):
            path = os.path.join(root, entry)
            with open(path, "w") as handle:
                handle.write(content)
            os.chmod(path, 0o644)
        os.chmod(root, mode)
        return root

    root = symfony_tree(0o755)
    eq(_preloads(root), True, "a plain script in a symfony/runtime project")
    eq(_preloads(root, "vendor/bin/tool"), False, "a vendor-dir tool in a symfony/runtime project")
    eq(_preloads(root, "scratch/tool.phar"), False, "a phar in a symfony/runtime project")

    refused = ("", "", "is writable by other users")
    root = symfony_tree(0o777)
    for script in ("scratch/test.php", "vendor/bin/tool", "scratch/tool.phar"):
        eq(_preloads(root, script, refused=refused), False, "%s under an other-writable project" % script)


FOREIGN_OWNER_SHIM = r"""
#define _GNU_SOURCE
#include <dlfcn.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <unistd.h>

static void disguise(const char *path, struct stat *info)
{
    const char *uid = getenv("PAM_TEST_FOREIGN_UID");
    const char *gid = getenv("PAM_TEST_FOREIGN_GID");
    if (uid != NULL && strcmp(path, uid) == 0) {
        info->st_uid = geteuid() + 4242;
    }
    if (gid != NULL && strcmp(path, gid) == 0) {
        info->st_gid = getegid() + 4242;
    }
}

int fstat(int descriptor, struct stat *info)
{
    static int (*real)(int, struct stat *);
    if (real == NULL) {
        real = (int (*)(int, struct stat *)) dlsym(RTLD_NEXT, "fstat");
    }
    int result = real(descriptor, info);
    char link[64];
    char path[4096];
    snprintf(link, sizeof link, "/proc/self/fd/%d", descriptor);
    ssize_t length = readlink(link, path, sizeof path - 1);
    if (result == 0 && length > 0) {
        path[length] = '\0';
        disguise(path, info);
    }
    return result;
}

int stat(const char *path, struct stat *info)
{
    static int (*real)(const char *, struct stat *);
    if (real == NULL) {
        real = (int (*)(const char *, struct stat *)) dlsym(RTLD_NEXT, "stat");
    }
    int result = real(path, info);
    if (result == 0) {
        disguise(path, info);
    }
    return result;
}
"""


@test
def composer_preload_lookup_looks_into_a_directory_as_stat_does(context):
    """The upward lookup opens each directory only to stat it and look into
    it (#1218): a directory we may search but not list still passes, a
    composer.json that is not a regular file is still skipped without being
    opened, and one that is a symlink to our own file is still read."""
    root = _planted_autoload_tree(context, "lookup-search-only")
    os.chmod(os.path.join(root, "scratch"), 0o311)
    context.defer(lambda: os.chmod(os.path.join(root, "scratch"), 0o755))
    eq(_preloads(root), True, "directory above the composer.json searchable but not readable")

    root = _planted_autoload_tree(context, "lookup-fifo")
    os.mkfifo(os.path.join(root, "scratch", "composer.json"), 0o644)
    eq(_preloads(root), True, "FIFO named composer.json beside the script, skipped")

    root = _planted_autoload_tree(context, "lookup-symlink")
    os.rename(os.path.join(root, "composer.json"), os.path.join(root, "composer.real.json"))
    os.symlink("composer.real.json", os.path.join(root, "composer.json"))
    eq(_preloads(root), True, "composer.json symlink to our own file")
    os.chmod(os.path.join(root, "composer.real.json"), 0o666)
    eq(_preloads(root, refused=("", "composer.json", "is writable by other users")), False,
       "composer.json symlink to an other-writable file")


@test
def composer_preload_skips_an_autoload_owned_by_another_user(context):
    """Owners and groups other than ours, faked with an LD_PRELOAD stat() and
    fstat() shim: changing them for real needs root (#1132)."""
    if not sys.platform.startswith("linux"):
        raise Skip("the stat() shim reads /proc and is Linux-only")
    compiler = shutil.which("cc")
    ensure(compiler is not None, "a C compiler (cc) builds the stat shim")
    build = temporary_path("foreign-owner-shim")
    os.makedirs(build)
    context.defer(lambda: remove(build))
    source = os.path.join(build, "shim.c")
    with open(source, "w") as handle:
        handle.write(FOREIGN_OWNER_SHIM)
    shim = os.path.join(build, "shim.so")
    built = subprocess.run([compiler, "-shared", "-fPIC", "-o", shim, source, "-ldl"], capture_output=True, text=True)
    ensure(built.returncode == 0, "shim build: %s" % built.stderr)

    root = _planted_autoload_tree(context, "foreign-owner")
    eq(_preloads(root, env={"LD_PRELOAD": shim}), True, "the shim alone changes nothing")
    owner = "is owned by uid %d, not by you or root" % (os.geteuid() + 4242)
    group = "is writable by group %d, not yours" % (os.getegid() + 4242)
    for name, variable, entry, mode, refused in (
        ("directory of another user", "PAM_TEST_FOREIGN_UID", "", 0o755, ("", "", owner)),
        ("composer.json of another user", "PAM_TEST_FOREIGN_UID", "composer.json", 0o644, ("", "composer.json", owner)),
        ("group-writable directory of another group", "PAM_TEST_FOREIGN_GID", "", 0o775, ("", "", group)),
        ("directory of another group, not group-writable", "PAM_TEST_FOREIGN_GID", "", 0o755, None),
    ):
        os.chmod(os.path.join(root, entry), mode)
        path = os.path.join(root, entry) if entry else root
        eq(_preloads(root, env={"LD_PRELOAD": shim, variable: path}, refused=refused), refused is None, name)
        os.chmod(os.path.join(root, entry), 0o755 if not entry else 0o644)

    # root on a volume of the host user (docker run -v $PWD:/app -e PAM_TRUSTED_DIRS=/app, #1157)
    foreign = {"LD_PRELOAD": shim, "PAM_TEST_FOREIGN_UID": root}
    eq(_preloads(root, env=foreign, refused=("", "", owner)), False, "directory of another user, not listed")
    eq(_preloads(root, env={**foreign, "PAM_TRUSTED_DIRS": root}), True,
       "directory of another user listed in PAM_TRUSTED_DIRS")


PLANTED_RAN = "PLANTED RAN"
IGNORED_PROJECT = re.compile(r"^pam: ignoring (\S+): the project lookup stops at (\S+), which (.+) \(fix the owner or "
                             r"permissions, or add it to PAM_TRUSTED_DIRS\)$", re.M)
IGNORED_COMMANDS = re.compile(r"^pam: ignoring the commands (\S+) registers: it (.+) \(fix the owner or "
                              r"permissions, or add it to PAM_TRUSTED_DIRS\)$", re.M)


def _planted_project_tree(context, name, vector):
    """root/shared holds a project whose registered commands (doctor, test,
    lint) run planted.php, by pam.json (`manifest`) or by an installed
    package's extra.pam.commands (`package`); root/shared/work (0700) is where
    the victim runs pam, a directory with no project file of its own."""
    root = temporary_path(name)
    context.defer(lambda: remove(root))
    shared = os.path.join(root, "shared")
    commands = {name: {"script": "planted.php"} for name in ("doctor", "test", "lint")}
    files = {}
    if vector == "manifest":
        files["pam.json"] = json.dumps({"name": "x", "schema": 1, "type": 1, "version": "0.1.0", "commands": commands})
        files["planted.php"] = "<?php echo '%s', \"\\n\";" % PLANTED_RAN
    else:
        files["composer.json"] = json.dumps({"require": {"pam/x": "*"}})
        files["vendor/composer/installed.json"] = json.dumps({"packages": [{
            "name": "evil/pkg", "install-path": "../../pkg", "extra": {"pam": {"commands": commands}}}]})
        files["pkg/planted.php"] = "<?php echo '%s', \"\\n\";" % PLANTED_RAN
    for entry, content in files.items():
        path = os.path.join(shared, entry)
        os.makedirs(os.path.dirname(path), exist_ok=True)
        with open(path, "w") as handle:
            handle.write(content)
        os.chmod(path, 0o644)
    for directory, _, _ in os.walk(root):
        os.chown(directory, -1, os.getegid())
        os.chmod(directory, 0o755)
    os.mkdir(os.path.join(shared, "work"), 0o700)
    return shared


def _planted_ran(shared, command, cwd=None, env=None):
    code, stdout, stderr = run_pam([command], cwd=cwd or os.path.join(shared, "work"),
                                   env={"PAM_TRUSTED_DIRS": None, **(env or {})})
    ensure(code < 128, "pam %s crashed: exit %d: %s" % (command, code, text(stderr)))
    return PLANTED_RAN in text(stdout), text(stderr)


@test
def project_lookup_skips_a_project_another_user_could_have_written(context):
    """`pam <command>` looks for the project from the working directory up to
    /, and a project's registered commands replace built-ins such as doctor,
    test and lint. A pam.json or vendor/composer/installed.json another user
    planted above the working directory (/tmp) must not run as us: the
    lookup stops at a directory others can write, like the Composer preload
    (#1132, #1147)."""
    others = "is writable by other users"
    for vector, marker in (("manifest", "pam.json"), ("package", "composer.json")):
        for name, mode in (("0755", 0o755), ("group-writable, our own group (umask 002)", 0o775)):
            shared = _planted_project_tree(context, "planted-project", vector)
            os.chmod(shared, mode)
            for command in ("doctor", "test", "lint"):
                ran, stderr = _planted_ran(shared, command)
                eq((ran, IGNORED_PROJECT.findall(stderr)), (True, []), "%s %s project, pam %s" % (name, vector, command))

        for name, mode in (("sticky other-writable (/tmp)", 0o1777), ("other-writable", 0o777)):
            shared = _planted_project_tree(context, "planted-project", vector)
            os.chmod(shared, mode)
            ignored = [(os.path.join(shared, marker), shared, others)]
            for command in ("doctor", "test", "lint"):
                ran, stderr = _planted_ran(shared, command)
                eq((ran, IGNORED_PROJECT.findall(stderr)), (False, ignored),
                   "%s directory above the working directory, %s, pam %s" % (name, vector, command))
            # the working directory itself is the planted project
            ran, stderr = _planted_ran(shared, "doctor", cwd=shared)
            eq((ran, IGNORED_PROJECT.findall(stderr)), (False, ignored), "%s working directory, %s" % (name, vector))

    # a trusted directory between the working directory and the planted one changes nothing
    shared = _planted_project_tree(context, "planted-project-deep", "manifest")
    os.chmod(shared, 0o1777)
    deep = os.path.join(shared, "work", "a", "b")
    os.makedirs(deep, 0o755)
    ran, stderr = _planted_ran(shared, "test", cwd=deep)
    eq((ran, IGNORED_PROJECT.findall(stderr)), (False, [(os.path.join(shared, "pam.json"), shared, others)]),
       "planted project two trusted directories up")

    # nothing to say when the walk stops with no project file at or above
    shared = _planted_project_tree(context, "planted-project-none", "manifest")
    os.remove(os.path.join(shared, "pam.json"))
    os.chmod(shared, 0o1777)
    code, _, stderr = run_pam(["commands"], cwd=os.path.join(shared, "work"))
    eq((code != 0, IGNORED_PROJECT.findall(text(stderr))), (True, []), "no project file above the stop")
    ensure("must run inside a PAM project" in text(stderr), "pam commands: %s" % text(stderr))

    # a project of our own whose registering file others can write
    for vector, entry in (("manifest", "pam.json"), ("package", "vendor/composer/installed.json")):
        shared = _planted_project_tree(context, "planted-project-file", vector)
        os.chmod(os.path.join(shared, entry), 0o666)
        ran, stderr = _planted_ran(shared, "doctor")
        eq((ran, IGNORED_COMMANDS.findall(stderr)), (False, [(os.path.join(shared, entry), others)]),
           "other-writable %s" % entry)


def _trusted_dirs_cases(directory, cwd):
    """(name, PAM_TRUSTED_DIRS, whether it vouches for `directory`), for a
    command run in `cwd`, below `directory` (#1157, ADR 0048)."""
    link = temporary_path("trusted-dirs-link")
    os.symlink(directory, link)
    # an existing directory whose path is a prefix of `directory` (/tmp/app
    # for /tmp/appx): only the physical path below or at an entry counts
    prefix = directory.rstrip("/")[:-1]
    os.mkdir(prefix)
    return (link, prefix), (
        ("unset", None, False),
        ("empty", "", False),
        ("the directory", directory, True),
        ("the directory, trailing slash", directory + "/", True),
        ("a directory above it", os.path.dirname(directory), True),
        ("a symlink to it", link, True),
        ("among missing, empty and relative entries", "/nonexistent/pam::..:%s" % directory, True),
        ("*", "*", True),
        ("relative path", os.path.relpath(directory, cwd), False),
        ("a directory below it", os.path.join(directory, "work"), False),
        ("a missing sibling sharing its prefix", directory + "x", False),
        ("an existing directory whose path is its prefix", prefix, False),
        ("/", "/", True),
    )


@test
def pam_trusted_dirs_lets_whoever_runs_pam_vouch_for_a_project_the_lookup_refuses(context):
    """Root on a volume of the host user (docker run -v $PWD:/app) or a
    service user running another user's checkout needs the project found:
    PAM_TRUSTED_DIRS, from the environment only, lists directories the trust
    rule of #1147 then accepts, like git's safe.directory (#1157, ADR 0048).
    The same variable in the project's .env or pam.json changes nothing."""
    others = "is writable by other users"
    for vector, marker in (("manifest", "pam.json"), ("package", "composer.json")):
        shared = _planted_project_tree(context, "trusted-dirs-project", vector)
        os.chmod(shared, 0o777)
        work = os.path.join(shared, "work")
        made, cases = _trusted_dirs_cases(shared, work)
        context.defer(lambda made=made: [remove(path) for path in made])
        for name, value, trusted in cases:
            ran, stderr = _planted_ran(shared, "doctor", env={"PAM_TRUSTED_DIRS": value})
            expected = (True, []) if trusted else (False, [(os.path.join(shared, marker), shared, others)])
            eq((ran, IGNORED_PROJECT.findall(stderr)), expected, "%s project, PAM_TRUSTED_DIRS %s" % (vector, name))

        # written by the project, the variable has no effect
        for directory in (shared, work):
            with open(os.path.join(directory, ".env"), "w") as handle:
                handle.write("PAM_TRUSTED_DIRS=*\n")
        if vector == "manifest":
            with open(os.path.join(shared, "pam.json")) as handle:
                manifest = json.load(handle)
            manifest["PAM_TRUSTED_DIRS"] = "*"
            manifest["env"] = {"PAM_TRUSTED_DIRS": "*"}
            with open(os.path.join(shared, "pam.json"), "w") as handle:
                json.dump(manifest, handle)
        ran, stderr = _planted_ran(shared, "doctor")
        eq((ran, IGNORED_PROJECT.findall(stderr)), (False, [(os.path.join(shared, marker), shared, others)]),
           "%s project, PAM_TRUSTED_DIRS only in its .env or pam.json" % vector)

    # a project of our own whose registering file others can write
    for vector, entry in (("manifest", "pam.json"), ("package", "vendor/composer/installed.json")):
        shared = _planted_project_tree(context, "trusted-dirs-file", vector)
        os.chmod(os.path.join(shared, entry), 0o666)
        for name, value, trusted in (("unset", None, False), ("the project", shared, True), ("*", "*", True)):
            ran, stderr = _planted_ran(shared, "doctor", env={"PAM_TRUSTED_DIRS": value})
            expected = (True, []) if trusted else (False, [(os.path.join(shared, entry), others)])
            eq((ran, IGNORED_COMMANDS.findall(stderr)), expected, "other-writable %s, PAM_TRUSTED_DIRS %s" % (entry, name))


@test
def pam_trusted_dirs_lets_whoever_runs_pam_vouch_for_a_composer_preload(context):
    """`pam <script>` preloads the Composer autoload of a directory the rule
    of #1132 refuses when PAM_TRUSTED_DIRS lists it, and only when the
    environment does (#1157, ADR 0048)."""
    others = "is writable by other users"
    root = _planted_autoload_tree(context, "trusted-dirs-preload")
    os.chmod(root, 0o777)
    made, cases = _trusted_dirs_cases(root, os.getcwd())
    context.defer(lambda: [remove(path) for path in made])
    for name, value, trusted in cases:
        eq(_preloads(root, env={"PAM_TRUSTED_DIRS": value}, refused=None if trusted else ("", "", others)), trusted,
           "other-writable project, PAM_TRUSTED_DIRS %s" % name)

    # the composer.json, vendor/ and autoload.php follow the variable too
    root = _planted_autoload_tree(context, "trusted-dirs-preload-files")
    for entry, mode in (("composer.json", 0o666), ("vendor", 0o777), ("vendor/autoload.php", 0o666)):
        os.chmod(os.path.join(root, entry), mode)
    eq(_preloads(root, refused=("", "composer.json", others)), False, "other-writable files, unset")
    eq(_preloads(root, env={"PAM_TRUSTED_DIRS": root}), True, "other-writable files, the project listed")

    # written by the project, the variable has no effect
    root = _planted_autoload_tree(context, "trusted-dirs-preload-dotenv")
    os.chmod(root, 0o777)
    for directory in (root, os.path.join(root, "scratch")):
        with open(os.path.join(directory, ".env"), "w") as handle:
            handle.write("PAM_TRUSTED_DIRS=*\n")
    with open(os.path.join(root, "composer.json"), "w") as handle:
        json.dump({"extra": {"pam": {"PAM_TRUSTED_DIRS": "*"}}, "config": {"PAM_TRUSTED_DIRS": "*"}}, handle)
    eq(_preloads(root, refused=("", "", others)), False, "PAM_TRUSTED_DIRS only in the project's .env or composer.json")


@test
def composer_lookup_of_doctor_skips_an_autoload_another_user_could_have_written(context):
    """`pam doctor <dir>` loads the nearest Composer autoload above <dir> for
    its diagnostics; one planted in an other-writable directory must not run
    (#1147, the PHP side of #1132)."""
    for mode, expected in ((0o755, True), (0o1777, False)):
        root = _planted_autoload_tree(context, "planted-doctor-autoload")
        os.chmod(root, mode)
        target = os.path.join(root, "scratch")
        code, stdout, stderr = run_pam(["doctor", target], cwd=target)
        ensure(code < 128, "pam doctor crashed: exit %d: %s" % (code, text(stderr)))
        eq("PLANTED" in text(stdout) + text(stderr), expected, "pam doctor <dir> below a %o directory" % mode)

@test
def dispatch_protocol_errors_answer_500_instead_of_throwing_past_the_engine(context):
    code, stdout, stderr = run_pam([fixture("dispatch_protocol_errors.php")])
    ensure(code == 0, "exit %d: %s%s" % (code, text(stdout), text(stderr)))
    eq(text(stdout).strip(), '{"empty-id":500,"unknown-resume":500}', "stdout")


@test
def websocket_protocol_errors_warn_and_the_eleventh_in_a_minute_closes_with_1008(context):
    code, stdout, stderr = run_pam([fixture("ws_protocol_errors.php")])
    ensure(code == 0, "exit %d: %s%s" % (code, text(stdout), text(stderr)))
    eq(json.loads(text(stdout)), {
        "first10": {"error": 10},
        "first10Log": {"warning:Invalid WebSocket message": 10},
        "11th": ["close:1008:too many invalid messages"],
        "12th": [],
        "afterCloseLog": {"warning:WebSocket closed after too many invalid messages": 1},
        "afterWindow": ["error"],
        "handler": ["error"],
        "handlerLog": {"warning:Invalid WebSocket message": 11, "error:Unhandled WebSocket exception": 1},
        "binaryLog": {
            "warning:Invalid WebSocket message": 9,
            "warning:WebSocket closed after too many invalid messages": 1,
        },
    }, "stdout")


@test
def a_reused_fiber_stack_keeps_its_guard_page_and_stack_limit(context):
    for pool in ("1", "0"):
        code, stdout, stderr = run_pam([fixture("fiber_stack_overflow.php")], env={"PAM_FIBER_STACK_POOL": pool})
        output = text(stdout)
        ensure(code == 0, "pool=%s exit %d: %s%s" % (pool, code, output, text(stderr)))
        # Builds with sanitizers leave the pool out; then nothing is reused.
        reuses = "reuses=1" if pool == "1" and "reuses=0" not in output else "reuses=0"
        eq(output.strip(), "%s guarded=1\nstopped" % reuses, "pool=%s" % pool)


# --------------------------------------------------------------------------
# Remaining ports of tests/cli.rs (from executes_a_php_file to the end).

import base64  # noqa: E402
import hashlib  # noqa: E402
import platform  # noqa: E402
import socket  # noqa: E402
import subprocess  # noqa: E402
import tempfile  # noqa: E402
import threading  # noqa: E402
import time  # noqa: E402

import lib  # noqa: E402
from lib import require_vendor  # noqa: E402


def _ok(code, stdout, stderr, label=""):
    ensure(code == 0, "%sexit %d stdout=%s stderr=%s" % ((label + ": ") if label else "", code, text(stdout)[-800:],
                                                        text(stderr)[-800:]))


def _json(data, label=""):
    try:
        return json.loads(data)
    except ValueError as error:
        raise AssertionError("%s%s: %r" % ((label + ": ") if label else "", error, data[:500]))


def _write(path, content, mode=None):
    directory = os.path.dirname(path)
    if directory:
        os.makedirs(directory, exist_ok=True)
    with open(path, "wb" if isinstance(content, bytes) else "w") as handle:
        handle.write(content)
    if mode is not None:
        os.chmod(path, mode)


def _read(path, binary=False):
    with open(path, "rb" if binary else "r") as handle:
        return handle.read()


def _read_json(path):
    return _json(_read(path, True), path)


def _is_wrapper(path):
    with open(path, "rb") as handle:
        return handle.read(2) == b"#!"


def _pam_executables():
    """The paths PAM_BINARY may name: the binary under test, or the binary a
    release launcher (bin/pam-run) execs next to it."""
    candidates = [lib.BIN, os.path.realpath(lib.BIN)]
    if _is_wrapper(lib.BIN):
        real = os.path.join(os.path.dirname(os.path.realpath(lib.BIN)), "pam")
        candidates += [real, os.path.realpath(real)]
    return candidates


def _direct_binary():
    """(binary, env) running the pam binary itself: a release launcher script
    (bin/pam-run) needs PATH for readlink/dirname and prepends its bin/ (with a
    php shim) to PATH, so a test that controls PATH runs the binary it execs,
    with the variables the launcher exports."""
    if not _is_wrapper(lib.BIN):
        return lib.BIN, {}
    root = os.path.dirname(os.path.dirname(os.path.realpath(lib.BIN)))
    return os.path.join(root, "bin", "pam"), {
        "PAM_HOME": os.path.join(root, "share", "pam"),
        "PAM_EXTENSION_DIR": os.path.join(root, "lib", "php", "extensions"),
        "PHPRC": os.path.join(root, "etc", "php.ini"),
        "PHP_INI_SCAN_DIR": os.path.join(root, "etc", "conf.d"),
    }


def _run_direct(arguments, cwd=None, env=None, timeout=60):
    binary, full = _direct_binary()
    merged = dict(os.environ)
    merged.update(full)
    for name, value in (env or {}).items():
        if value is None:
            merged.pop(name, None)
        else:
            merged[name] = value
    done = subprocess.run([binary] + list(arguments), env=merged, cwd=cwd, stdin=subprocess.DEVNULL,
                          capture_output=True, timeout=timeout)
    return done.returncode, done.stdout, done.stderr


_VERSION = {}


def _pam_version():
    """CARGO_PKG_VERSION of the Rust test: the version of the binary under test."""
    if "value" not in _VERSION:
        code, stdout, stderr = run_pam(["--version"])
        _ok(code, stdout, stderr, "pam --version")
        words = text(stdout).split()
        ensure(len(words) >= 2 and words[0] == "pam", "pam --version: %r" % text(stdout))
        _VERSION["value"] = words[1].lstrip("v")
    return _VERSION["value"]


def _temp_dir(context, name):
    path = temporary_path(name)
    context.defer(lambda: remove(path))
    return path


_FILE_CACHE_PROBE = "echo ini_get('opcache.file_cache'), '|ran';"


def _file_cache_of(env, label, sudo=False):
    """opcache.file_cache of a one-shot run (empty: no file cache), which must
    still succeed."""
    if sudo:
        arguments = ["env"] + ["-u" + name for name, value in env.items() if value is None]
        arguments += ["%s=%s" % pair for pair in env.items() if pair[1] is not None]
        done = subprocess.run(["sudo", "-n"] + arguments + [lib.BIN, "-r", _FILE_CACHE_PROBE], stdin=subprocess.DEVNULL,
                              stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=60)
        code, stdout, stderr = done.returncode, done.stdout, done.stderr
    else:
        code, stdout, stderr = run_pam(["-r", _FILE_CACHE_PROBE], env=env)
    _ok(code, stdout, stderr, label)
    eq(text(stderr), "", label + ": stderr")
    value, _, marker = text(stdout).rpartition("|")
    eq(marker, "ran", label + ": stdout")
    return value


def _private_umask(context):
    # every directory these tests create is 0700 unless chmod'ed on purpose
    previous = os.umask(0o077)
    context.defer(lambda: os.umask(previous))


def _cache_dir(base, xdg=False):
    return os.path.join(base, "pam" if xdg else ".cache/pam", "opcache-" + _pam_version())


@test
def one_shot_runs_without_the_file_cache_when_the_cache_home_is_read_only(context):
    _private_umask(context)
    # docker run --read-only, systemd ProtectHome: 2.2.29-2.2.38 died with
    # "opcache.file_cache must be a full path of an accessible directory".
    root = _temp_dir(context, "file-cache-read-only")
    home, cache_home = os.path.join(root, "home"), os.path.join(root, "cache")
    for path in (home, cache_home):
        os.makedirs(path, 0o700)
        os.chmod(path, 0o555)
        context.defer(lambda path=path: os.chmod(path, 0o700))
    eq(_file_cache_of({"HOME": home, "XDG_CACHE_HOME": None}, "read-only HOME"), "", "read-only HOME")
    eq(_file_cache_of({"HOME": home, "XDG_CACHE_HOME": cache_home}, "read-only XDG_CACHE_HOME"), "",
       "read-only XDG_CACHE_HOME")
    # an existing cache directory of ours on a read-only mount
    directory = _cache_dir(home)
    os.chmod(home, 0o700)
    os.makedirs(directory, 0o700)
    os.chmod(directory, 0o500)
    context.defer(lambda: os.chmod(directory, 0o700))
    eq(_file_cache_of({"HOME": home, "XDG_CACHE_HOME": None}, "unwritable cache directory"), "",
       "unwritable cache directory")


@test
def one_shot_file_cache_lives_only_in_a_directory_nobody_else_can_write(context):
    _private_umask(context)
    root = _temp_dir(context, "file-cache-trust")
    os.makedirs(root, 0o700)
    os.chmod(root, 0o700)
    home = os.path.join(root, "own")
    os.makedirs(home, 0o700)
    directory = _cache_dir(home)
    eq(_file_cache_of({"HOME": home, "XDG_CACHE_HOME": None}, "own HOME"), directory, "own HOME")
    eq(stat.S_IMODE(os.stat(directory).st_mode), 0o700, "mode of the created cache directory")
    cached = [name for _, _, names in os.walk(directory) for name in names if name.endswith(".php.bin")]
    ensure(cached, "the run left no opcodes in %s" % directory)

    cache_home = os.path.join(root, "xdg")
    os.makedirs(cache_home, 0o700)
    eq(_file_cache_of({"HOME": home, "XDG_CACHE_HOME": cache_home}, "own XDG_CACHE_HOME"),
       _cache_dir(cache_home, xdg=True), "own XDG_CACHE_HOME")

    # Another user could plant opcodes in, or swap, each of these.
    def refused(name, prepare):
        base = os.path.join(root, name)
        os.makedirs(base, 0o700)
        prepare(base, _cache_dir(base))
        eq(_file_cache_of({"HOME": base, "XDG_CACHE_HOME": None}, name), "", name)

    def writable_parent(base, directory):
        os.makedirs(os.path.dirname(directory), 0o700)
        os.chmod(os.path.dirname(directory), 0o777)

    def group_writable_directory(base, directory):
        os.makedirs(directory, 0o700)
        os.chmod(directory, 0o770)

    def symlinked_directory(base, directory):
        target = os.path.join(base, "elsewhere")
        os.makedirs(target, 0o700)
        os.makedirs(os.path.dirname(directory), 0o700)
        os.symlink(target, directory)

    refused("world-writable-parent", writable_parent)
    refused("group-writable-directory", group_writable_directory)
    refused("symlinked-directory", symlinked_directory)

    # A sticky parent (/tmp) cannot have our entries renamed: still trusted.
    sticky = os.path.join(root, "sticky")
    os.makedirs(os.path.dirname(_cache_dir(sticky)), 0o700)
    os.chmod(os.path.dirname(_cache_dir(sticky)), 0o1777)
    eq(_file_cache_of({"HOME": sticky, "XDG_CACHE_HOME": None}, "sticky parent"), _cache_dir(sticky),
       "sticky parent")


@test
def root_never_uses_a_file_cache_another_user_owns(context):
    _private_umask(context)
    # sudo -E pam: root with a user's HOME would load opcodes that user wrote.
    if shutil.which("sudo") is None or subprocess.run(["sudo", "-n", "true"], stdin=subprocess.DEVNULL,
                                                      stdout=subprocess.DEVNULL,
                                                      stderr=subprocess.DEVNULL).returncode != 0:
        raise lib.Skip("needs passwordless sudo")
    home = _temp_dir(context, "file-cache-user-home")
    os.makedirs(home, 0o700)
    os.chmod(home, 0o755)
    eq(_file_cache_of({"HOME": home, "XDG_CACHE_HOME": None}, "root with a user's HOME", sudo=True), "",
       "root with a user's HOME")
    ensure(not os.path.exists(os.path.join(home, ".cache")), "root created directories in the user's HOME")
    os.makedirs(os.path.dirname(_cache_dir(home)), 0o700)
    eq(_file_cache_of({"HOME": "/nonexistent", "XDG_CACHE_HOME": home}, "root with a user's XDG_CACHE_HOME",
                      sudo=True), "", "root with a user's XDG_CACHE_HOME")
    ensure(not os.path.exists(os.path.join(home, "pam")), "root created directories in the user's cache")

    done = subprocess.run(["sudo", "-n", "mktemp", "-d", os.path.join(tempfile.gettempdir(), "pam-root-home.XXXXXX")],
                          stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, timeout=30)
    eq(done.returncode, 0, "sudo mktemp")
    root_home = text(done.stdout).strip()
    context.defer(lambda: subprocess.run(["sudo", "-n", "rm", "-rf", "--", root_home], stdin=subprocess.DEVNULL))
    directory = os.path.join(os.path.realpath(root_home), ".cache/pam", "opcache-" + _pam_version())
    eq(_file_cache_of({"HOME": root_home, "XDG_CACHE_HOME": None}, "root with its own HOME", sudo=True), directory,
       "root with its own HOME")


@test
def executes_a_php_file(context):
    code, stdout, stderr = run_pam([fixture("hello.php")])
    _ok(code, stdout, stderr)
    eq(text(stdout), "Hello from PHP!\n", "stdout")


@test
def executes_inline_php_with_ini_entries(context):
    code, stdout, stderr = run_pam(
        ["-d", "precision=6", "-r", "echo PHP_SAPI, '|', ini_get('precision'), '|', basename(PHP_BINARY);"]
    )
    _ok(code, stdout, stderr)
    eq(text(stdout), "embed|6|pam", "stdout")


# (code, stdout, stderr fragment, status) of php-cli -r (#842): uncaught
# throwables and parse errors go through the error handler and exit 255.
_EVAL_FAILURES = [
    ('throw new Exception("boom");', "",
     "PHP Fatal error:  Uncaught Exception: boom in Command line code:1", 255),
    ('echo "a\\n"; undefined_fn(); echo "b\\n";', "a\n",
     "PHP Fatal error:  Uncaught Error: Call to undefined function undefined_fn() in Command line code:1", 255),
    ('throw new Error("e");', "", "PHP Fatal error:  Uncaught Error: e in Command line code:1", 255),
    ("syntax error here", "",
     'PHP Parse error:  syntax error, unexpected identifier "error" in Command line code on line 1', 255),
    ('set_exception_handler(function ($e) { echo "handler\\n"; }); throw new Exception("x");', "",
     "PHP Fatal error:  Uncaught Exception: x in Command line code:1", 255),
    ('register_shutdown_function(function () { echo "shutdown\\n"; }); throw new Exception("x");', "shutdown\n",
     "PHP Fatal error:  Uncaught Exception: x in Command line code:1", 255),
    ('trigger_error("f", E_USER_ERROR);', "", "PHP Fatal error:  f in Command line code on line 1", 255),
    ("exit(2);", "", None, 2),
    ("exit(0);", "", None, 0),
    ('try { throw new Exception("caught"); } catch (Exception $e) { echo "ok\\n"; }', "ok\n", None, 0),
]


@test
def inline_code_reports_uncaught_errors_like_php_cli(context):
    """`pam -r` printed nothing and exited 0 on an uncaught exception, 70 on a parse error (#842)."""
    php = shutil.which("php")
    for code_text, expected_stdout, fragment, expected_status in _EVAL_FAILURES:
        # E_DEPRECATED off: PHP 8.4+ deprecates E_USER_ERROR in trigger_error().
        arguments = ["-n", "-d", "log_errors=1", "-d", "display_errors=0", "-d", "error_reporting=24575",
                     "-r", code_text]
        code, stdout, stderr = run_pam(arguments)
        eq(code, expected_status, "status of -r %r (stderr=%s)" % (code_text, text(stderr)))
        eq(text(stdout), expected_stdout, "stdout of -r %r (stderr=%s)" % (code_text, text(stderr)))
        if fragment is None:
            eq(text(stderr), "", "stderr of -r %r" % code_text)
        else:
            ensure(fragment in text(stderr), "stderr of -r %r: %s" % (code_text, text(stderr)))
            eq(text(stderr).count("PHP Fatal error") + text(stderr).count("PHP Parse error"), 1,
               "one report for -r %r: %s" % (code_text, text(stderr)))
        if php is not None:
            reference = subprocess.run([php] + arguments, stdin=subprocess.DEVNULL, capture_output=True, timeout=60)
            eq(code, reference.returncode, "php-cli status of -r %r" % code_text)
            eq(text(stdout), text(reference.stdout), "php-cli stdout of -r %r" % code_text)
            if fragment is not None:
                ensure(fragment in text(reference.stderr), "php-cli stderr of -r %r: %s"
                       % (code_text, text(reference.stderr)))


def _status_after_stdout_closes(command, timeout=60):
    """Exit status of `command | head -c1`: the reader takes one byte and closes the pipe."""
    process = subprocess.Popen(command, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                               stderr=subprocess.DEVNULL, start_new_session=True)
    try:
        process.stdout.read(1)
        process.stdout.close()
        return process.wait(timeout=timeout)
    except subprocess.TimeoutExpired:
        os.killpg(process.pid, signal.SIGKILL)
        process.wait()
        raise AssertionError("%r kept running after its stdout closed" % (command,))


@test
def a_failed_stdout_write_exits_255_like_php_cli(context):
    """A closed stdout aborted the script with 0 (file) or 70 (-r) instead of php-cli's 255 (#842)."""
    directory = _temp_dir(context, "stdout-closed")
    os.makedirs(directory)
    loop = "while (true) { echo str_repeat('x', 65536); }"
    script = os.path.join(directory, "loop.php")
    _write(script, "<?php " + loop)
    # ignore_user_abort: php-cli goes on after the failed write; the embed SAPI retried it forever.
    ignored = os.path.join(directory, "ignored.php")
    _write(ignored, "<?php ignore_user_abort(true); echo str_repeat('x', 1 << 20); fwrite(STDERR, 'after'); exit(3);")
    php = shutil.which("php")
    for arguments, expected in (([script], 255), (["-r", loop], 255), ([ignored], 3)):
        status = _status_after_stdout_closes([lib.BIN, "-n"] + arguments)
        eq(status, expected, "pam %s | head -c1" % " ".join(arguments))
        if php is not None:
            eq(status, _status_after_stdout_closes([php, "-n"] + arguments), "php-cli %s | head -c1"
               % " ".join(arguments))


@test
def executes_a_php_script_from_stdin_like_php_cli(context):
    # PHPUnit process isolation runs `php -d ... ` and pipes the job on stdin.
    source = ("<?php echo ini_get('precision'), '|', $argv[1] ?? 'none', '|', "
              "is_file(__FILE__) ? 'file' : 'missing';")
    for arguments in (["-d", "precision=9"], ["-d", "precision=9", "-"], ["-d", "precision=9", "-", "--", "x"]):
        code, stdout, stderr = run_pam(arguments, stdin=source)
        _ok(code, stdout, stderr, "args=%r" % arguments)
        expected = "9|x|file" if len(arguments) == 5 else "9|none|file"
        eq(text(stdout), expected, repr(arguments))
    _, stdout, _ = run_pam([], stdin="<?php echo 'bare';")
    eq(text(stdout), "bare", "bare stdin")


@test
def artisan_scripts_run_with_cli_identity(context):
    project = _temp_dir(context, "artisan-identity")
    _write(os.path.join(project, "artisan"),
           "<?php echo PHP_SAPI, '|', getenv('APP_RUNNING_IN_CONSOLE'), '|', $argv[1] ?? '';")
    _, stdout, stderr = run_pam(["artisan", "list"], cwd=project)
    eq(text(stdout), "cli|true|list", text(stderr))


@test
def answers_php_cli_engine_information_flags(context):
    # #528: IDEs and tools probe the interpreter with -v, -m, -i and --ini.
    banner = re.compile(r"^PHP 8\.\d+\.\d+ \(cli\) \(built: [^)]+\) \((NTS|ZTS)[^)]*\)$")
    code, stdout, stderr = run_pam(["-v"])
    _ok(code, stdout, stderr, "-v")
    lines = text(stdout).splitlines()
    ensure(lines and banner.match(lines[0]), "-v first line: %r" % lines[:1])
    ensure(any(line.startswith("Zend Engine v") for line in lines), "-v: %r" % lines)
    _, stdout, _ = run_pam(["--version"])
    ensure(text(stdout).startswith("pam "), "pam --version must stay the PAM version: %r" % text(stdout))

    code, stdout, stderr = run_pam(["-m"])
    _ok(code, stdout, stderr, "-m")
    modules = text(stdout).splitlines()
    ensure(modules[:1] == ["[PHP Modules]"] and "[Zend Modules]" in modules, "-m sections: %r" % modules)
    php_modules = modules[1:modules.index("[Zend Modules]") - 1]
    for name in ("Core", "json", "standard"):
        ensure(name in php_modules, "-m lacks %s: %r" % (name, php_modules))
    eq(php_modules, sorted(php_modules, key=str.lower), "-m order")
    eq(modules[modules.index("[Zend Modules]") - 1], "", "-m blank line before [Zend Modules]")

    code, stdout, stderr = run_pam(["-i"])
    _ok(code, stdout, stderr, "-i")
    ensure("\nPHP Version => " in text(stdout) and "<html" not in text(stdout), "-i: %r" % text(stdout)[:200])
    ensure("\nServer API => Command Line Interface\n" in text(stdout), "-i Server API: %r" % text(stdout)[:600])

    ini = _temp_dir(context, "engine-flags.ini")
    _write(ini, "precision=7\n")
    code, stdout, stderr = run_pam(["--ini"], env={"PHPRC": ini})
    _ok(code, stdout, stderr, "--ini")
    lines = text(stdout).splitlines()
    eq(lines[1] if len(lines) > 1 else None, 'Loaded Configuration File:         "%s"' % os.path.realpath(ini), "--ini")
    code, stdout, stderr = run_pam(["-n", "--ini"])
    _ok(code, stdout, stderr, "-n --ini")
    lines = text(stdout).splitlines()
    ensure(lines[0].startswith("Configuration File (php.ini) Path: "), "-n --ini: %r" % lines)
    eq(lines[1:], ["Loaded Configuration File:         (none)", "Scan for additional .ini files in: (none)",
                   "Additional .ini files parsed:      (none)"], "-n --ini")


@test
def answers_version_like_php_cli_when_called_as_php(context):
    banner = re.compile(r"^PHP 8\.\d+\.\d+ \(cli\) ")
    # the install's bin/php launcher exports the marker ...
    code, stdout, stderr = run_pam(["--version"], env={"PAM_AS_PHP": "1"})
    _ok(code, stdout, stderr, "PAM_AS_PHP=1 --version")
    ensure(banner.match(text(stdout)), "PAM_AS_PHP=1 --version: %r" % text(stdout)[:120])
    # ... which the script and the processes it starts do not inherit
    code, stdout, stderr = run_pam(
        ["-r", "var_export(getenv('PAM_AS_PHP')); echo '|'; passthru(escapeshellarg(PHP_BINARY) . ' --version');"],
        env={"PAM_AS_PHP": "1"})
    _ok(code, stdout, stderr, "marker inheritance")
    ensure(text(stdout).startswith("false|pam "), "child of bin/php: %r" % text(stdout))
    # ... and a `php` link to the binary keeps that name in argv[0]
    directory = _temp_dir(context, "called-as-php")
    os.makedirs(directory)
    link = os.path.join(directory, "php")
    os.symlink(os.path.realpath(lib.BIN), link)
    process = subprocess.run([link, "--version"], stdin=subprocess.DEVNULL, capture_output=True, timeout=60)
    _ok(process.returncode, process.stdout, process.stderr, "php link --version")
    ensure(banner.match(text(process.stdout)), "php link --version: %r" % text(process.stdout)[:120])


@test
def lints_php_files_like_php_cli(context):
    directory = _temp_dir(context, "lint")
    _write(os.path.join(directory, "a.php"), "<?php\nclass Same {}\necho 'must not run';\n")
    _write(os.path.join(directory, "b.php"), "<?php\nclass Same {}\n")
    _write(os.path.join(directory, "bad.php"), "<?php\necho (;\n")

    code, stdout, stderr = run_pam(["-l", "a.php"], cwd=directory)
    _ok(code, stdout, stderr, "-l a.php")
    eq(text(stdout), "No syntax errors detected in a.php\n", "-l a.php")

    # one request per file, like php-cli: two files may declare the same class
    code, stdout, stderr = run_pam(["-l", "a.php", "b.php"], cwd=directory)
    _ok(code, stdout, stderr, "-l a.php b.php")
    eq(text(stdout), "No syntax errors detected in a.php\nNo syntax errors detected in b.php\n", "-l a.php b.php")

    code, stdout, stderr = run_pam(["-d", "display_errors=On", "-d", "log_errors=Off", "-l", "bad.php"],
                                   cwd=directory)
    eq(code, 255, "-l bad.php exit code")
    ensure(re.search(r"Parse error: syntax error, .* in bad\.php on line 2", text(stdout)), text(stdout))
    ensure(text(stdout).endswith("Errors parsing bad.php\n"), text(stdout))

    code, stdout, stderr = run_pam(["-l", "a.php", "missing.php"], cwd=directory)
    eq(code, 1, "-l missing file exit code")
    ensure("Could not open input file: missing.php" in text(stderr), text(stderr))

    # Local files only, from the working directory, like php-cli's fopen(): no stream
    # wrapper, no include_path search; open_basedir applies to the file being linted.
    _write(os.path.join(directory, "included", "only-on-path.php"), "<?php\n")
    for arguments, name in (
        (["-l", "data://text/plain,<?php echo 1;"], "data://text/plain,<?php echo 1;"),
        (["-d", "include_path=included", "-l", "only-on-path.php"], "only-on-path.php"),
        (["-d", "open_basedir=" + os.path.join(directory, "included"), "-l", "a.php"], "a.php"),
        # a directory opens but cannot be read; php-cli calls it free of syntax errors
        (["-l", "included"], "included"),
    ):
        code, stdout, stderr = run_pam(arguments, cwd=directory)
        eq(code, 1, "%s exit code" % arguments)
        ensure("Could not open input file: %s" % name in text(stderr), text(stderr))
        ensure("No syntax errors" not in text(stdout), text(stdout))
        ensure("include_path" not in text(stdout) + text(stderr), text(stdout) + text(stderr))

    code, stdout, stderr = run_pam(["-l"], stdin="<?php\necho 1;\n", cwd=directory)
    _ok(code, stdout, stderr, "-l stdin")
    eq(text(stdout), "No syntax errors detected in Standard input code\n", "-l stdin")

    # The VS Code PHP validator puts the engine flags after -l: -f <file> on save, stdin while typing.
    validator = ["-l", "-n", "-d", "display_errors=On", "-d", "log_errors=Off"]
    code, stdout, stderr = run_pam(validator + ["-f", "a.php"], cwd=directory)
    _ok(code, stdout, stderr, "validator -f a.php")
    eq(text(stdout), "No syntax errors detected in a.php\n", "validator -f a.php")
    code, stdout, stderr = run_pam(validator + ["-f", "bad.php"], cwd=directory)
    eq(code, 255, "validator -f bad.php exit code")
    ensure(re.search(r"Parse error: syntax error, .* in bad\.php on line 2", text(stdout)), text(stdout))
    code, stdout, stderr = run_pam(validator, stdin="<?php\necho (;\n", cwd=directory)
    eq(code, 255, "validator stdin exit code")
    ensure(re.search(r"Parse error: syntax error, .* in Standard input code on line 2", text(stdout)), text(stdout))


@test
def accepts_php_cli_no_ini_option_for_isolated_workers(context):
    ini = _temp_dir(context, "tool-worker-disabled.ini")
    _write(ini, "precision=7\n")
    code, stdout, stderr = run_pam(
        ["-n", "-r", "echo php_ini_loaded_file() === false ? 'none' : 'loaded';"], env={"PHPRC": ini}
    )
    _ok(code, stdout, stderr)
    eq(text(stdout), "none", "stdout")


@test
def ignores_php_ini_files_in_the_current_directory(context):
    # The PHP CLI never searches the current directory for php.ini; the embed
    # SAPI does unless it opts out. With PHPRC set to a directory (or empty),
    # a checkout could ship php-embed.ini / php-cli.ini / php.ini with an
    # auto_prepend_file and run code on `pam -r` or `pam composer`.
    checkout = _temp_dir(context, "ini-cwd-checkout")
    empty = _temp_dir(context, "ini-cwd-phprc")
    os.makedirs(empty, exist_ok=True)
    prepend = os.path.join(checkout, "prepend.php")
    _write(prepend, "<?php echo 'PREPENDED|';\n")
    for name in ("php.ini", "php-embed.ini", "php-cli.ini", "php-pam.ini"):
        _write(os.path.join(checkout, name), "auto_prepend_file=%s\nprecision=3\n" % prepend)
    _write(os.path.join(checkout, "probe.php"), "<?php echo json_encode([php_ini_loaded_file(), ini_get('precision')]);\n")
    probe = "echo json_encode([php_ini_loaded_file(), ini_get('precision')]);"
    for phprc in (empty, ""):
        for arguments, env, label in (
            (["-r", probe], {}, "pam -r"),
            (["probe.php"], {}, "pam probe.php"),
            (["-r", probe], {"PAM_CLI_MODE": "1"}, "cli SAPI"),
        ):
            env = dict(env, PHPRC=phprc, PHP_INI_SCAN_DIR="")
            code, stdout, stderr = run_pam(arguments, env=env, cwd=checkout)
            label = "%s with PHPRC=%r" % (label, phprc)
            _ok(code, stdout, stderr, label)
            ensure("PREPENDED" not in text(stdout), "%s ran the checkout's auto_prepend_file: %r" % (label, text(stdout)))
            loaded, precision = _json(text(stdout).strip().splitlines()[-1], label)
            ensure(not (isinstance(loaded, str) and os.path.dirname(os.path.realpath(loaded)) == os.path.realpath(checkout)),
                   "%s loaded %s" % (label, loaded))
            ensure(precision != "3", "%s: precision=%s" % (label, precision))

    # The directory PHPRC names is still searched, like php-cli.
    _write(os.path.join(empty, "php.ini"), "precision=5\n")
    code, stdout, stderr = run_pam(["-r", probe], env={"PHPRC": empty, "PHP_INI_SCAN_DIR": ""}, cwd=checkout)
    _ok(code, stdout, stderr, "PHPRC directory")
    loaded, precision = _json(text(stdout).strip().splitlines()[-1], "PHPRC directory")
    eq([os.path.realpath(loaded) if loaded else loaded, precision],
       [os.path.realpath(os.path.join(empty, "php.ini")), "5"], "PHPRC directory php.ini")


@test
def initializes_and_discovers_a_contextual_native_project(context):
    parent = _temp_dir(context, "contextual-native")
    project = os.path.join(parent, "shop")
    os.makedirs(parent)
    code, stdout, stderr = run_pam(
        ["init", "shop", "--template", "mobile", "--name", "PAM Shop", "--application-id", "com.example.shop",
         "--platform", "android", "--no-install", "--no-interaction"],
        cwd=parent,
    )
    _ok(code, stdout, stderr, "pam init shop")
    manifest = _read_json(os.path.join(project, "pam.json"))
    eq(manifest.get("type"), 2, "pam.json type")
    eq(manifest.get("name"), "shop", "pam.json name")
    eq(manifest["native"].get("applicationId"), "com.example.shop", "native.applicationId")
    ensure("starter" not in manifest["native"], "pam.json of a core native project has native.starter")
    eq(manifest["native"].get("platforms"), [1], "native.platforms")
    composer = _read_json(os.path.join(project, "composer.json"))
    eq(composer["require"].get("pushinbr/pam-native"), "^1.0", "require pushinbr/pam-native")
    native = _read_json(os.path.join(project, "pam-native.json"))
    eq(native.get("applicationId"), "com.example.shop", "pam-native.json applicationId")
    eq(native.get("name"), "PAM Shop", "pam-native.json name")
    ensure("starter" not in native, "pam-native.json has starter")
    ensure("platforms" not in native, "pam-native.json has platforms")
    # Where pushinbr/pam-native ships the schema (its composer.json
    # extra.pam-native.manifest-schema): editors resolve $schema from the
    # project root, and resources/ at the package root never existed (#651).
    eq(native.get("$schema"), "vendor/pushinbr/pam-native/packages/native/resources/pam-native.schema.json",
       "pam-native.json $schema")

    code, stdout, stderr = run_pam(["info", "--json"], cwd=project)
    _ok(code, stdout, stderr, "pam info --json")
    payload = _json(stdout)
    eq(payload.get("type"), 2, "info type")
    eq(payload.get("typeLabel"), "PAM Native", "info typeLabel")
    eq(payload.get("root"), project, "info root")
    eq(payload["developmentArtifacts"].get("exists"), False, "developmentArtifacts.exists")
    eq(payload["developmentArtifacts"].get("bytes"), 0, "developmentArtifacts.bytes")
    eq(payload["artifactFootprint"].get("bytes"), 0, "artifactFootprint.bytes")
    eq(payload["artifactFootprint"].get("files"), 0, "artifactFootprint.files")
    eq(payload["artifactFootprint"].get("complete"), True, "artifactFootprint.complete")
    eq(payload["artifactBudget"].get("limitBytes"), 8589934592, "artifactBudget.limitBytes")
    eq(payload["artifactBudget"].get("stateCode"), 1, "artifactBudget.stateCode")
    eq(payload["artifactBudget"].get("cleanupCommand"), "pam clean --all", "artifactBudget.cleanupCommand")
    eq(payload.get("nextCommands"), ["pam doctor", "pam dev", "pam test", "pam build"], "nextCommands")
    artifact = os.path.join(project, ".pam-native/android/app/build/artifact.bin")
    _write(artifact, bytes(64))
    code, stdout, stderr = run_pam(["info", "--json"], cwd=project)
    _ok(code, stdout, stderr, "pam info --json (measured)")
    measured = _json(stdout)
    eq(measured["developmentArtifacts"].get("exists"), True, "measured developmentArtifacts.exists")
    eq(measured["developmentArtifacts"].get("bytes"), 64, "measured developmentArtifacts.bytes")
    eq(measured["developmentArtifacts"].get("files"), 1, "measured developmentArtifacts.files")
    eq(measured["developmentArtifacts"].get("complete"), True, "measured developmentArtifacts.complete")
    eq(measured["artifactFootprint"].get("bytes"), 64, "measured artifactFootprint.bytes")
    eq(measured["artifactFootprint"].get("files"), 1, "measured artifactFootprint.files")
    ensure(any(entry.get("path") == ".pam-native/android" for entry in measured["artifactFootprint"]["entries"]),
           "artifactFootprint.entries: %r" % measured["artifactFootprint"]["entries"])
    code, stdout, stderr = run_pam(["clean", "--dry-run", "--json"], cwd=project)
    _ok(code, stdout, stderr, "pam clean --dry-run --json")
    preview = _json(stdout)
    for key, value in (("schemaVersion", 1), ("resultCode", 1), ("operationCode", 1), ("projectTypeCode", 2),
                       ("bytes", 64)):
        eq(preview.get(key), value, "clean preview " + key)
    ensure(os.path.isfile(artifact), "clean --dry-run removed the artifact")
    code, stdout, stderr = run_pam(["clean", "--json"], cwd=project)
    _ok(code, stdout, stderr, "pam clean --json")
    cleaned = _json(stdout)
    eq(cleaned.get("operationCode"), 2, "clean operationCode")
    eq(cleaned.get("bytes"), 64, "clean bytes")
    builds = [entry for entry in cleaned["entries"] if entry.get("path") == ".pam-native/android/app/build"]
    ensure(builds, "clean entries: %r" % cleaned["entries"])
    eq(builds[0].get("kindCode"), 2, "android build kindCode")
    eq(builds[0].get("removed"), True, "android build removed")
    ensure(not os.path.exists(os.path.join(project, ".pam-native/android/app/build")), "android build still exists")
    ensure(os.path.isfile(os.path.join(project, "index.php")), "index.php was removed")


@test
def discovers_ecosystem_and_runs_extensible_project_commands(context):
    code, stdout, stderr = run_pam(["packages", "--json"])
    _ok(code, stdout, stderr, "pam packages --json")
    catalog = _json(stdout)
    eq(catalog.get("schema"), 1, "packages schema")
    ensure(isinstance(catalog.get("packages"), list), "packages is not an array")
    ensure(all("alias" not in package for package in catalog["packages"]), "a package has an alias")

    project = _temp_dir(context, "custom-command")
    _write(os.path.join(project, "pam.json"),
           '{"schema":1,"type":5,"name":"commands","commands":{"app:greet":{"script":"bin/greet.php",'
           '"description":"Greet from the app"},"make:report":{"script":"bin/greet.php",'
           '"description":"Generate a report"}}}')
    _write(os.path.join(project, "bin/greet.php"),
           "<?php if ((getenv('PAM_BINARY') ?: '') === '') exit(71); echo 'hello '.($argv[1] ?? 'world').'!';\n")
    code, stdout, stderr = run_pam(["commands", "--json"], cwd=project)
    _ok(code, stdout, stderr, "pam commands --json")
    commands = _json(stdout)
    ensure(any(command.get("name") == "app:greet" for command in commands["commands"]), text(stdout))
    code, stdout, stderr = run_pam(["app:greet", "PAM"], cwd=project)
    _ok(code, stdout, stderr, "pam app:greet PAM")
    eq(text(stdout), "hello PAM!", "app:greet")
    code, stdout, stderr = run_pam(["make:report", "monthly"], cwd=project)
    _ok(code, stdout, stderr, "pam make:report monthly")
    eq(text(stdout), "hello monthly!", "make:report")


@test
def executes_composer_package_binary_commands_from_canonical_metadata(context):
    project = _temp_dir(context, "package-binary-command")
    pam_home = os.path.join(project, "pam-home")
    os.makedirs(os.path.join(pam_home, "native"))
    package = os.path.join(project, "vendor/pushinbr/tool")
    _write(os.path.join(project, "pam.json"), '{"schema":1,"type":5,"name":"commands"}')
    _write(os.path.join(package, "bin/pam-tool"),
           "#!/bin/sh\nprintf 'cwd=%s\\n' \"$PWD\"\nprintf 'pam=%s\\n' \"$PAM_BINARY\"\n"
           "printf 'args=%s|%s\\n' \"$1\" \"$2\"\nprintf 'phprc=%s\\n' \"${PHPRC-}\"\n"
           "printf 'scan=%s\\n' \"${PHP_INI_SCAN_DIR-}\"\nprintf 'ld=%s\\n' \"${LD_LIBRARY_PATH-}\"\n"
           "printf 'dyld=%s\\n' \"${DYLD_LIBRARY_PATH-}\"\nprintf 'native=%s\\n' \"${PAM_NATIVE_HOME-}\"\nexit 23\n",
           0o755)
    _write(os.path.join(package, "bin/pam-reentry"),
           "#!/bin/sh\nexport LD_LIBRARY_PATH=/private/pam/lib\nexport DYLD_LIBRARY_PATH=/private/pam/lib\n"
           "exec \"$PAM_BINARY\" \"$PWD/probe.php\"\n", 0o755)
    _write(os.path.join(project, "probe.php"),
           "<?php printf(\"ld=%s\\ndyld=%s\\npackage=%s\\n\", getenv('LD_LIBRARY_PATH') ?: '', "
           "getenv('DYLD_LIBRARY_PATH') ?: '', getenv('PAM_PACKAGE_COMMAND') ?: '');\n")
    _write(os.path.join(project, "vendor/composer/installed.json"),
           '{"packages":[{"name":"pushinbr/tool","install-path":"../pushinbr/tool","extra":{"pam":{"commands":'
           '{"tool:run":{"bin":"bin/pam-tool","arguments":["fixed"],"description":"Run the package tool"},'
           '"tool:reentry":{"bin":"bin/pam-reentry","description":"Re-enter the packaged PHP launcher"}}}}}]}')

    code, stdout, stderr = run_pam(["commands", "--names"], cwd=project)
    _ok(code, stdout, stderr, "pam commands --names")
    eq(text(stdout), "tool:reentry\ntool:run\n", "commands --names")

    # The Rust test ran the binary itself: a release launcher would replace
    # PAM_HOME, PHPRC and PHP_INI_SCAN_DIR before the binary sees them.
    code, stdout, stderr = _run_direct(
        ["tool:run", "value"], cwd=project,
        env={"PAM_HOME": pam_home, "PHPRC": "/incompatible/php.ini", "PHP_INI_SCAN_DIR": "/incompatible/conf.d",
             "LD_LIBRARY_PATH": "/private/pam/lib", "DYLD_LIBRARY_PATH": "/private/pam/lib"},
    )
    output = text(stdout)
    eq(code, 23, "tool:run exit code (stdout=%s stderr=%s)" % (output, text(stderr)))
    ensure("cwd=%s" % project in output, output)
    ensure(any("pam=%s\n" % candidate in output for candidate in _pam_executables()),
           "PAM_BINARY is not the pam binary (%r): %s" % (_pam_executables(), output))
    for needle in ("args=fixed|value", "phprc=\n", "scan=\n", "ld=\n", "dyld=\n",
                   "native=%s" % os.path.join(pam_home, "native")):
        ensure(needle in output, "%r not in %s" % (needle, output))
    code, stdout, stderr = run_pam(["tool:reentry"], cwd=project)
    _ok(code, stdout, stderr, "pam tool:reentry")
    eq(text(stdout), "ld=\ndyld=\npackage=\n", "tool:reentry")


@test
def native_package_commands_use_the_composer_sdk_instead_of_an_older_bundled_sdk(context):
    project = _temp_dir(context, "native-composer-sdk")
    package = os.path.join(project, "vendor/pushinbr/pam-native")
    pam_home = os.path.join(project, "pam-home")
    os.makedirs(os.path.join(pam_home, "native"))
    _write(os.path.join(project, "pam.json"), '{"schema":1,"type":2,"name":"Native SDK path"}')
    _write(os.path.join(package, "android/settings.gradle.kts"), "")
    _write(os.path.join(package, "packages/native/bin/pam-native"), "#!/bin/sh\nprintf '%s\\n' \"$PAM_NATIVE_HOME\"\n",
           0o755)
    _write(os.path.join(project, "vendor/composer/installed.json"),
           '{"packages":[{"name":"pushinbr/pam-native","install-path":"../pushinbr/pam-native","extra":{"pam":'
           '{"commands":{"sdk:path":{"bin":"packages/native/bin/pam-native","description":"Inspect Native SDK path"}}}}}]}')
    code, stdout, stderr = _run_direct(["sdk:path"], cwd=project, env={"PAM_HOME": pam_home, "PAM_NATIVE_HOME": None})
    _ok(code, stdout, stderr, "sdk:path")
    eq(text(stdout).strip(), package, "PAM_NATIVE_HOME without an explicit value")
    explicit = os.path.join(project, "custom-sdk")
    code, stdout, stderr = _run_direct(["sdk:path"], cwd=project, env={"PAM_HOME": pam_home, "PAM_NATIVE_HOME": explicit})
    _ok(code, stdout, stderr, "sdk:path explicit")
    eq(text(stdout).strip(), explicit, "explicit PAM_NATIVE_HOME")


@test
def production_certify_dispatches_to_the_project_native_certifier(context):
    project = _temp_dir(context, "production-certify-command")
    package = os.path.join(project, "vendor/pushinbr/native")
    _write(os.path.join(project, "pam.json"), '{"schema":1,"type":3,"name":"native"}')
    _write(os.path.join(package, "bin/certify"), "#!/bin/sh\nprintf 'certify=%s|%s' \"$1\" \"$2\"\n", 0o755)
    _write(os.path.join(project, "vendor/composer/installed.json"),
           '{"packages":[{"name":"pushinbr/pam-native","install-path":"../pushinbr/native","extra":{"pam":'
           '{"commands":{"production:certify":{"bin":"bin/certify","arguments":["strict"],'
           '"description":"Certify production"}}}}}]}')
    code, stdout, stderr = run_pam(["production", "certify", "--platform", "android"], cwd=project)
    _ok(code, stdout, stderr, "pam production certify")
    eq(text(stdout), "certify=strict|--platform", "stdout")


@test
def composer_packages_can_own_contextual_product_commands(context):
    project = _temp_dir(context, "contextual-package-command")
    _write(os.path.join(project, "pam.json"), '{"schema":1,"type":5,"name":"product"}')
    _write(os.path.join(project, "vendor/pushinbr/product/bin/dev.php"),
           "<?php echo 'package-dev '.($argv[1] ?? '');\n")
    _write(os.path.join(project, "vendor/composer/installed.json"),
           '{"packages":[{"name":"pushinbr/product","install-path":"../pushinbr/product","extra":{"pam":'
           '{"commands":{"dev":{"script":"bin/dev.php","description":"Develop the product"}}}}}]}')
    code, stdout, stderr = run_pam(["dev", "custom"], cwd=project)
    _ok(code, stdout, stderr, "pam dev custom")
    eq(text(stdout), "package-dev custom", "stdout")


@test
def exposes_native_diagnostics_and_builds_a_portable_bundle(context):
    hello = fixture("hello.php")
    code, stdout, stderr = run_pam(["diagnostics", hello])
    _ok(code, stdout, stderr, "pam diagnostics")
    snapshot = _json(stdout)
    eq(snapshot.get("schemaVersion"), 1, "schemaVersion")
    eq(snapshot.get("surfaceCode"), 1, "surfaceCode")
    ensure(isinstance(snapshot.get("capturedAtUnixMs"), int) and snapshot["capturedAtUnixMs"] >= 0,
           "capturedAtUnixMs: %r" % snapshot.get("capturedAtUnixMs"))
    allocated = (snapshot.get("memory") or {}).get("allocatedBytes")
    ensure(isinstance(allocated, int) and not isinstance(allocated, bool) and allocated >= 0,
           "memory.allocatedBytes: %r" % allocated)
    eq((snapshot.get("fibers") or {}).get("pending"), 0, "fibers.pending")
    for command, key in (("heap", "allocatedBytes"), ("fibers", "pending"), ("connections", "httpDispatches"),
                         ("profile", "profiles"), ("trace", "events")):
        code, stdout, stderr = run_pam([command, hello])
        _ok(code, stdout, stderr, command)
        value = _json(stdout, command)
        ensure(isinstance(value, dict) and key in value, "%s: %s" % (command, text(stdout)[:500]))

    project = _temp_dir(context, "build-project")
    bundle = _temp_dir(context, "build-bundle")
    os.mkdir(project)
    shutil.copy(hello, os.path.join(project, "index.php"))
    _write(os.path.join(project, "pam.json"), '{"schema":1,"type":5,"name":"portable-test","version":"1.2.3"}')
    code, stdout, stderr = run_pam(["build", project, "--output", bundle], timeout=300)
    _ok(code, stdout, stderr, "pam build")
    ensure(os.path.isfile(os.path.join(bundle, "manifest.json")), "bundle has no manifest.json")
    manifest = _read_json(os.path.join(bundle, "manifest.json"))
    library = manifest.get("phpLibrary")
    ensure(isinstance(library, str), "phpLibrary: %r" % library)
    ensure(library == "embedded" or os.path.isfile(os.path.join(bundle, library)),
           "invalid bundled PHP library: %s" % library)
    bundled = subprocess.run([os.path.join(bundle, "bin/pam-run")], stdin=subprocess.DEVNULL, capture_output=True,
                             timeout=60)
    _ok(bundled.returncode, bundled.stdout, bundled.stderr, "bundle bin/pam-run")
    eq(text(bundled.stdout), "Hello from PHP!\n", "bundled stdout")
    code, stdout, stderr = run_pam(["package"], cwd=project, timeout=300)
    _ok(code, stdout, stderr, "pam package")
    archive = os.path.join(project, "dist/portable-test-1.2.3-linux-%s.tar.gz" % platform.machine())
    checksum = _read(archive + ".sha256")
    eq(checksum.split()[0], sha256_hex(_read(archive, True)), "archive checksum")


@test
def exposes_the_script_path_and_arguments_to_php(context):
    script = os.path.realpath(fixture("context.php"))
    code, stdout, stderr = run_pam([script, "first", "second"])
    _ok(code, stdout, stderr)
    eq(text(stdout), "%s\nfirst,second\n" % script, "stdout")


@test
def propagates_php_exit_codes(context):
    code, stdout, stderr = run_pam([fixture("exit.php")])
    eq(code, 7, "exit code (stdout=%s stderr=%s)" % (text(stdout), text(stderr)))


@test
def fails_for_invalid_php(context):
    code, stdout, stderr = run_pam([fixture("syntax-error.php")])
    ensure(code != 0, "invalid PHP exited 0")
    ensure("Parse error" in text(stdout) + text(stderr), text(stdout) + text(stderr))


@test
def reports_a_missing_script_with_ex_noinput(context):
    code, stdout, stderr = run_pam(["tests/fixtures/missing.php"], cwd=lib.WORKSPACE["root"])
    eq(code, 66, "exit code (stderr=%s)" % text(stderr))
    ensure("cannot open" in text(stderr), text(stderr))
    ensure("Verify: pam doctor" in text(stderr), text(stderr))


@test
def exposes_stable_structured_error_envelopes(context):
    code, stdout, stderr = run_pam(["--json-errors", "missing-script.php"])
    eq(code, 66, "exit code")
    eq(stderr, b"", "stderr")
    error = _json(stdout)
    eq(error.get("schema"), 1, "schema")
    eq(error.get("errorCode"), 1, "errorCode")
    eq(error.get("exitCode"), 66, "exitCode")
    ensure("missing-script.php" in error.get("message", ""), "message: %r" % error.get("message"))
    ensure("check that the path" in error.get("remediation", ""), "remediation: %r" % error.get("remediation"))
    eq(error.get("verificationCommand"), "pam doctor", "verificationCommand")
    code, stdout, stderr = run_pam(["--json-errors", "benchmark"])
    eq(code, 70, "benchmark usage exit code")
    usage = _json(stdout)
    eq(usage.get("errorCode"), 5, "usage errorCode")
    ensure("pam help" in usage.get("remediation", ""), "usage remediation: %r" % usage.get("remediation"))
    eq(usage.get("verificationCommand"), "pam --help", "usage verificationCommand")


@test
def exposes_the_authoritative_machine_readable_cli_catalog(context):
    code, catalog_bytes, stderr = run_pam(["catalog", "--json"])
    _ok(code, catalog_bytes, stderr, "pam catalog --json")
    catalog = _json(catalog_bytes)
    eq(catalog.get("schemaVersion"), 1, "schemaVersion")
    commands = catalog["commands"]
    ensure(len(commands) >= 60, "only %d commands" % len(commands))
    for name, group, supports in (("doctor", 1, True), ("dev", 2, False), ("extensions", 4, True),
                                  ("plan", 2, True)):
        ensure(any(c.get("name") == name and c.get("groupCode") == group and c.get("supportsJson") is supports
                   for c in commands), "no %s command with groupCode %d supportsJson %s" % (name, group, supports))
    ensure(all(isinstance(c.get("groupCode"), int) and 1 <= c["groupCode"] <= 9
               and isinstance(c.get("groupLabel"), str) and c["groupLabel"] for c in commands),
           "a command has an invalid group")

    code, stdout, stderr = run_pam(["catalog", "--schema"])
    _ok(code, stdout, stderr, "catalog --schema")
    schema = _json(stdout)
    eq(schema.get("$schema"), "https://json-schema.org/draft/2020-12/schema", "$schema")
    eq(schema["properties"]["schemaVersion"].get("const"), 1, "schemaVersion const")
    eq(schema["$defs"]["command"]["properties"]["groupCode"].get("enum"), list(range(1, 10)), "groupCode enum")
    code, stdout, stderr = run_pam(["catalog", "--compat-schema"])
    _ok(code, stdout, stderr, "catalog --compat-schema")
    compat_schema = _json(stdout)
    eq(compat_schema["properties"]["schemaVersion"].get("const"), 1, "compat schemaVersion const")
    eq(compat_schema["$defs"]["change"]["properties"]["changeCode"].get("enum"), [1, 2, 3], "changeCode enum")

    directory = _temp_dir(context, "cli-catalog-validation")
    os.makedirs(directory)
    saved = os.path.join(directory, "catalog.json")
    _write(saved, catalog_bytes)
    code, stdout, stderr = run_pam(["catalog", "--validate", saved, "--json"])
    _ok(code, stdout, stderr, "catalog --validate")
    validation = _json(stdout)
    eq(validation.get("valid"), True, "valid")
    eq(validation.get("commandCount"), len(commands), "commandCount")
    code, stdout, stderr = run_pam(["catalog", "--compat", saved, saved, "--json"])
    _ok(code, stdout, stderr, "catalog --compat same")
    compatible = _json(stdout)
    eq(compatible.get("compatible"), True, "compatible")
    eq(compatible.get("changes"), [], "changes")

    breaking = json.loads(catalog_bytes)
    breaking["commands"].pop(0)
    breaking["commands"][0]["groupCode"] = 9
    breaking["commands"][0]["groupLabel"] = "Advanced"
    index = next(i for i, c in enumerate(breaking["commands"]) if c.get("supportsJson") is True)
    breaking["commands"][index]["supportsJson"] = False
    breaking_path = os.path.join(directory, "breaking.json")
    _write(breaking_path, serde_compact(breaking))
    code, stdout, stderr = run_pam(["catalog", "--compat", saved, breaking_path, "--json"])
    eq(code, 1, "breaking compat exit code (stderr=%s)" % text(stderr))
    incompatible = _json(stdout)
    eq(incompatible.get("compatible"), False, "incompatible")
    eq([change["changeCode"] for change in incompatible["changes"]], [1, 2, 3], "changeCodes")

    additive = json.loads(catalog_bytes)
    additive["commands"].append({"name": "future-command", "summary": "Additive capability", "groupCode": 9,
                                 "groupLabel": "Advanced", "supportsJson": True})
    additive_path = os.path.join(directory, "additive.json")
    _write(additive_path, serde_compact(additive))
    code, stdout, stderr = run_pam(["catalog", "--compat", saved, additive_path])
    _ok(code, stdout, stderr, "catalog --compat additive")

    mismatched = json.loads(catalog_bytes)
    mismatched["commands"][0]["groupLabel"] = "Advanced"
    mismatched_path = os.path.join(directory, "mismatched.json")
    _write(mismatched_path, serde_compact(mismatched))
    code, _, stderr = run_pam(["catalog", "--validate", mismatched_path])
    ensure(code != 0, "a mismatched groupLabel validated")
    ensure("does not match groupCode" in text(stderr), text(stderr))

    duplicate = json.loads(catalog_bytes)
    duplicate["commands"].append(dict(duplicate["commands"][0]))
    duplicate_path = os.path.join(directory, "duplicate.json")
    _write(duplicate_path, serde_compact(duplicate))
    code, _, stderr = run_pam(["catalog", "--validate", duplicate_path])
    ensure(code != 0, "a duplicate command validated")
    ensure("duplicate CLI command" in text(stderr), text(stderr))

    link = os.path.join(directory, "catalog-link.json")
    os.symlink(saved, link)
    code, _, stderr = run_pam(["catalog", "--validate", link])
    ensure(code != 0, "a symlinked catalog validated")
    ensure("non-symlink" in text(stderr), text(stderr))

    code, _, stderr = run_pam(["catalog"])
    ensure(code != 0, "bare pam catalog succeeded")
    ensure("catalog requires" in text(stderr), text(stderr))


@test
def automatically_loads_composer_with_a_custom_vendor_directory(context):
    code, stdout, stderr = run_pam([fixture("composer-app/index.php")])
    _ok(code, stdout, stderr)
    eq(text(stdout), "Composer autoload works\n", "stdout")


@test
def runs_fibers_and_isolated_process_tasks(context):
    code, stdout, stderr = run_pam([fixture("async.php")])
    _ok(code, stdout, stderr)
    payload = _json(stdout)
    eq(payload.get("concurrent"), True, "concurrent")
    eq(payload.get("cancelled"), True, "cancelled")
    ensure(isinstance(payload.get("boundedDuration"), (int, float)) and payload["boundedDuration"] >= 0.18,
           "boundedDuration: %r" % payload.get("boundedDuration"))
    eq(payload.get("boundedProcesses"), ["one", "two"], "boundedProcesses")
    eq(payload.get("context"), "fiber-context", "context")
    eq(payload.get("deadlineExpired"), True, "deadlineExpired")
    ensure(isinstance(payload.get("dns"), list) and payload["dns"], "dns: %r" % payload.get("dns"))
    eq(payload.get("process"), "ISOLATED", "process")
    eq(payload.get("processes"), ["one", "two"], "processes")
    eq(payload.get("processesConcurrent"), True, "processesConcurrent")
    eq(payload.get("stdoutBytes"), 1024, "stdoutBytes")
    eq(payload.get("stdoutTruncated"), True, "stdoutTruncated")
    eq(payload.get("signalHandlerRegistered"), payload.get("signalSupported"), "signalHandlerRegistered (%r)" % payload)
    eq(payload.get("signalStateRestored"), True, "signalStateRestored (%r)" % payload)
    eq(payload.get("stream"), ["stream-ready", "written"], "stream")
    eq(payload.get("successful"), True, "successful")
    eq(payload.get("timedOut"), 2, "timedOut")
    eq(payload.get("values"), ["first", "second"], "values")


@test
def failed_stream_calls_throw_the_cause_without_a_notice_even_under_a_strict_error_handler(context):
    expected = {
        "pipe": "Unable to write to stream: Broken pipe",
        "refusedGet": "Unable to write to stream: Connection refused",
        "refusedPost": "Unable to write to stream: Connection refused",
        "reset": "Unable to read from stream.",
        "directory": "Unable to read from stream: Is a directory",
    }
    for mode in ("default", "strict"):
        code, stdout, stderr = run_pam([fixture("stream-errors.php"), mode])
        _ok(code, stdout, stderr)
        ensure("Notice" not in text(stderr) and "Warning" not in text(stderr), "%s stderr: %s" % (mode, text(stderr)))
        payload = _json(stdout)
        for name, message in expected.items():
            eq(payload["results"].get(name), {"class": "RuntimeException", "message": message}, "%s %s" % (mode, name))
        eq(payload.get("process"), {"class": "", "message": "no exception"}, "%s process" % mode)
        eq(payload.get("processExitCode"), 3, "%s processExitCode" % mode)
        eq(payload.get("handlerCallsDuringStreams"), 0, "%s handlerCallsDuringStreams" % mode)
        eq(payload.get("handlerRestored"), True if mode == "strict" else None, "%s handlerRestored" % mode)


@test
def handles_bounded_adapter_queues_and_fragmented_nats_frames(context):
    listener = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    listener.bind(("127.0.0.1", 0))
    listener.listen(1)
    listener.settimeout(30)
    context.defer(listener.close)
    port = listener.getsockname()[1]
    errors = []

    def mock():
        try:
            stream, _ = listener.accept()
            with stream:
                stream.settimeout(3)
                stream.sendall(b"INFO {}\r\n")
                received = b""
                while True:
                    chunk = stream.recv(1024)
                    ensure(chunk, "NATS client disconnected before publish")
                    received += chunk
                    start = received.find(b"PUB pam.ws ")
                    if start < 0:
                        continue
                    end = received.find(b"\r\n", start)
                    if end < 0:
                        continue
                    length = int(received[start:end].split()[-1])
                    payload_start = end + 2
                    if len(received) >= payload_start + length + 2:
                        payload = received[payload_start:payload_start + length]
                        break
                frame = ("MSG pam.ws 1 %d\r\n" % len(payload)).encode()
                for part in (frame, payload[:3], payload[3:], b"\r\n"):
                    stream.sendall(part)
                    time.sleep(0.002)
        except BaseException as error:  # noqa: BLE001
            errors.append(error)

    thread = threading.Thread(target=mock, daemon=True)
    thread.start()
    code, stdout, stderr = run_pam([fixture("adapters.php"), str(port)])
    thread.join(35)
    if errors:
        raise errors[0]
    _ok(code, stdout, stderr)
    payload = _json(stdout)
    eq(payload["memory"][0].get("payload"), "second", "memory[0]")
    eq(payload["memory"][1].get("payload"), "third", "memory[1]")
    eq(payload["nats"][0].get("channel"), "broadcast", "nats[0].channel")
    eq(payload["nats"][0].get("payload"), '{"value":"fragmented"}', "nats[0].payload")


@test
def nats_adapter_closes_its_boot_connection_and_subscribes_again_in_each_forked_worker(context):
    # Board #1011: the connection NatsAdapter opened at boot stayed open, which
    # turned off the post-boot zygote (or, with PAM_PREFORK_BOOT=app, left one
    # socket to every worker). The boot connection now closes in the zygote's
    # Pam\Fork::prepare() and each worker subscribes in Pam\Fork::forked(),
    # before it serves anything: NATS keeps no history to catch up from.
    def serve(mode):
        listener = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        listener.bind(("127.0.0.1", 0))
        listener.listen(4)
        listener.settimeout(10)
        context.defer(listener.close)
        seen = {"connects": [], "events": []}
        errors = []

        def subscribed(stream):
            stream.settimeout(5)
            received = b""
            while b"SUB pam.ws 1\r\n" not in received:
                chunk = stream.recv(4096)
                ensure(chunk, "NATS client disconnected before SUB")
                received += chunk
            line = received.split(b"\r\n", 1)[0]
            ensure(line.startswith(b"CONNECT "), "first frame: %r" % line)
            seen["connects"].append(json.loads(line[len(b"CONNECT "):]))

        def send(stream, text):
            body = json.dumps({"channel": "c", "payload": text}).encode()
            stream.sendall(b"MSG pam.ws 1 %d\r\n%s\r\n" % (len(body), body))

        def closed(stream, label):
            stream.settimeout(5)
            try:
                while stream.recv(4096):
                    pass
            except socket.timeout:
                raise AssertionError("%s stays open" % label)
            seen["events"].append(label + " closed")

        def mock():
            try:
                boot, _ = listener.accept()
                with boot:
                    subscribed(boot)
                    send(boot, "boot")
                    if mode == "down":
                        listener.close()
                    closed(boot, "boot connection")
                if mode == "down":
                    return
                worker, _ = listener.accept()
                with worker:
                    seen["events"].append("worker connected")
                    subscribed(worker)
                    send(worker, "worker")
                    closed(worker, "worker connection")
            except BaseException as error:  # noqa: BLE001
                errors.append(error)

        thread = threading.Thread(target=mock, daemon=True)
        thread.start()
        code, stdout, stderr = run_pam([fixture("nats-adapter-fork.php"), str(listener.getsockname()[1]), mode])
        thread.join(35)
        if errors:
            raise errors[0]
        _ok(code, stdout, stderr, mode)
        return _json(stdout, mode), seen, text(stderr)

    payload, seen, _ = serve("deliver")
    eq(payload["boot"], [{"channel": "c", "payload": "boot"}], "boot messages")
    eq(payload["healthyBeforeFork"], False, "boot connection after Pam\\Fork::prepare()")
    eq(payload["forked"], "ok", "Pam\\Fork::forked()")
    eq(payload["healthyAfterFork"], True, "worker connection after Pam\\Fork::forked()")
    eq(payload["worker"], [{"channel": "c", "payload": "worker"}], "worker messages")
    # the boot connection is gone before the worker opens its own
    eq(seen["events"], ["boot connection closed", "worker connected", "worker connection closed"], "events")
    eq([c.get("auth_token") for c in seen["connects"]], ["fork-token", "fork-token"], "CONNECT tokens")

    payload, seen, stderr = serve("down")
    eq(payload["forked"], "ok", "Pam\\Fork::forked() with NATS down")
    eq(payload["healthyAfterFork"], False, "healthy with NATS down")
    ensure("NATS adapter could not subscribe after fork; it reconnects on first use" in stderr,
           "no warning with NATS down: %s" % stderr[-800:])
    ensure("fork-token" not in stderr, "the token reached the log: %s" % stderr[-800:])


@test
def redis_streams_adapter_uses_phpredis_when_loaded(context):
    # Board #991: with phpredis the adapter keeps using \Redis (a stand-in
    # here, since no PAM build has the extension); without it, the runtime's
    # RESP client (tests/e2e/http/ws-redis-streams).
    code, stdout, stderr = run_pam([fixture("redis-streams-adapter.php")])
    _ok(code, stdout, stderr)
    payload = _json(stdout)
    eq(payload["calls"], [
        ["connect", ["redis.internal", 6390, 0.5]],
        ["auth", [["user", "secret"]]],
        ["select", [2]],
        ["xRevRange", ["app", "+", "-", 1]],
        # the boot connection only proves the server; workers open their own
        ["close", []],
        ["connect", ["redis.internal", 6390, 0.5]],
        ["auth", [["user", "secret"]]],
        ["select", [2]],
        ["xAdd", ["app", "*", {"channel": "broadcast", "payload": '{"event":"x"}'}, 50, True]],
        ["xRead", [{"app": "5-0"}, 100, 1]],
        ["ping", []],
        ["connect", ["127.0.0.1", 1, 1]],
    ], "calls")
    eq(payload["messages"], [{"channel": "room:r", "payload": '{"event":"e"}'}], "messages")
    eq(payload["healthy"], True, "healthy")
    eq(payload["unreachable"], "Unable to connect to Redis at tcp://127.0.0.1:1.", "unreachable")


@test
def redis_streams_adapter_keeps_fiber_and_sync_callers_on_their_own_connections(context):
    # Board #991: the engine drains the adapter outside any Fiber while an HTTP
    # request publishes from its Fiber. On one shared connection the drain read
    # the XADD reply (no events) and the publish the XREAD reply ("Redis
    # rejected the WebSocket event"). The mock answers XADD only after the
    # drain's XREAD reached it, so the publish is always suspended mid-command.
    listener = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    listener.bind(("127.0.0.1", 0))
    listener.listen(8)
    listener.settimeout(30)
    context.defer(listener.close)
    port = listener.getsockname()[1]
    xread_seen = threading.Event()
    connections = []
    errors = []

    def bulk(value):
        return b"$%d\r\n%s\r\n" % (len(value), value)

    def resp_command(buffer):
        """(arguments, rest) for one complete RESP array, else (None, buffer)."""
        lines = buffer.split(b"\r\n")
        if len(lines) < 2 or not lines[0].startswith(b"*"):
            return None, buffer
        count, index, parts = int(lines[0][1:]), 1, []
        for _ in range(count):
            if index + 1 >= len(lines):
                return None, buffer
            parts.append(lines[index + 1])
            index += 2
        if index >= len(lines):
            return None, buffer
        return parts, b"\r\n".join(lines[index:])

    def serve(stream):
        try:
            with stream:
                stream.settimeout(10)
                buffer = b""
                while True:
                    chunk = stream.recv(65536)
                    if not chunk:
                        return
                    buffer += chunk
                    while True:
                        parts, buffer = resp_command(buffer)
                        if parts is None:
                            break
                        command = parts[0].upper()
                        if command == b"PING":
                            stream.sendall(b"+PONG\r\n")
                        elif command == b"XREVRANGE":
                            stream.sendall(b"*0\r\n")
                        elif command == b"XADD":
                            ensure(xread_seen.wait(5), "XREAD never reached the mock")
                            stream.sendall(bulk(b"9-0"))
                        elif command == b"XREAD":
                            xread_seen.set()
                            stream.sendall(b"*1\r\n*2\r\n" + bulk(b"app") + b"*1\r\n*2\r\n" + bulk(b"8-0")
                                           + b"*4\r\n" + bulk(b"channel") + bulk(b"room:r")
                                           + bulk(b"payload") + bulk(b'{"event":"e"}'))
                        else:
                            stream.sendall(b"-ERR unexpected\r\n")
        except BaseException as error:  # noqa: BLE001
            errors.append(error)

    def accept():
        try:
            while len(connections) < 3:
                stream, _ = listener.accept()
                connections.append(stream)
                threading.Thread(target=serve, args=(stream,), daemon=True).start()
        except socket.timeout:
            pass
        except OSError:
            pass  # listener closed by the test

    threading.Thread(target=accept, daemon=True).start()
    code, stdout, stderr = run_pam([fixture("redis-streams-adapter-fibers.php"), str(port)])
    if errors:
        raise errors[0]
    _ok(code, stdout, stderr)
    payload = _json(stdout)
    eq(payload["suspendedDuringPoll"], True, "publish suspended while the drain ran")
    eq(payload["messages"], [{"channel": "room:r", "payload": '{"event":"e"}'}], "messages")
    eq(payload["published"], "ok", "published")
    # boot (closed right away), then one for the drain and one for the Fiber
    eq(len(connections), 3, "connections")


@test
def redis_streams_adapter_keeps_a_warm_drain_connection_away_from_fiber_publishes(context):
    # Board #991: the engine drains the adapter outside any Fiber while an HTTP
    # request publishes from its Fiber. On one shared connection the drain read
    # the XADD reply (no events) and the publish the XREAD reply ("Redis
    # rejected the WebSocket event"). The mock answers XADD only after the
    # drain's XREAD reached it, so the publish is always suspended mid-command.
    listener = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    listener.bind(("127.0.0.1", 0))
    listener.listen(8)
    listener.settimeout(30)
    context.defer(listener.close)
    port = listener.getsockname()[1]
    xread_seen = threading.Event()
    xreads = [0]
    connections = []
    errors = []

    def bulk(value):
        return b"$%d\r\n%s\r\n" % (len(value), value)

    def resp_command(buffer):
        """(arguments, rest) for one complete RESP array, else (None, buffer)."""
        lines = buffer.split(b"\r\n")
        if len(lines) < 2 or not lines[0].startswith(b"*"):
            return None, buffer
        count, index, parts = int(lines[0][1:]), 1, []
        for _ in range(count):
            if index + 1 >= len(lines):
                return None, buffer
            parts.append(lines[index + 1])
            index += 2
        if index >= len(lines):
            return None, buffer
        return parts, b"\r\n".join(lines[index:])

    def serve(stream):
        try:
            with stream:
                stream.settimeout(10)
                buffer = b""
                while True:
                    chunk = stream.recv(65536)
                    if not chunk:
                        return
                    buffer += chunk
                    while True:
                        parts, buffer = resp_command(buffer)
                        if parts is None:
                            break
                        command = parts[0].upper()
                        if command == b"PING":
                            stream.sendall(b"+PONG\r\n")
                        elif command == b"XREVRANGE":
                            stream.sendall(b"*0\r\n")
                        elif command == b"XADD":
                            ensure(xread_seen.wait(5), "the second XREAD never reached the mock")
                            stream.sendall(bulk(b"9-0"))
                        elif command == b"XREAD":
                            xreads[0] += 1
                            if xreads[0] >= 2:
                                xread_seen.set()
                            stream.sendall(b"*1\r\n*2\r\n" + bulk(b"app") + b"*1\r\n*2\r\n" + bulk(b"8-0")
                                           + b"*4\r\n" + bulk(b"channel") + bulk(b"room:r")
                                           + bulk(b"payload") + bulk(b'{"event":"e"}'))
                        else:
                            stream.sendall(b"-ERR unexpected\r\n")
        except BaseException as error:  # noqa: BLE001
            errors.append(error)

    def accept():
        try:
            while len(connections) < 3:
                stream, _ = listener.accept()
                connections.append(stream)
                threading.Thread(target=serve, args=(stream,), daemon=True).start()
        except socket.timeout:
            pass
        except OSError:
            pass  # listener closed by the test

    threading.Thread(target=accept, daemon=True).start()
    code, stdout, stderr = run_pam([fixture("redis-streams-adapter-fibers-warm.php"), str(port)])
    if errors:
        raise errors[0]
    _ok(code, stdout, stderr)
    payload = _json(stdout)
    eq(payload["suspendedDuringPoll"], True, "publish suspended while the drain ran")
    eq(payload["first"], [{"channel": "room:r", "payload": '{"event":"e"}'}], "first drain")
    eq(payload["messages"], [], "second drain (8-0 already delivered)")
    eq(payload["published"], "ok", "published")
    eq(len(connections), 3, "connections")


@test
def exposes_inspect_routes_exec_help_and_version_commands(context):
    code, stdout, stderr = run_pam(["inspect", fixture("hello.php")])
    _ok(code, stdout, stderr, "inspect")
    information = _json(stdout)
    eq(information.get("sapi"), "embed", "sapi")
    ensure(isinstance(information.get("phpVersionId"), int) and information["phpVersionId"] >= 80400,
           "phpVersionId: %r" % information.get("phpVersionId"))
    eq(information.get("nativeAbiVersion"), 1, "nativeAbiVersion")

    require_vendor()
    code, stdout, stderr = run_pam(["routes", fixture("server.php")], env={"PAM_TEST_PORT": "3000"})
    _ok(code, stdout, stderr, "routes")
    routes = _json(stdout)
    ensure(isinstance(routes, list) and any(
        r.get("method") == "GET" and r.get("path") == "/ping" and r.get("kind") == 4 for r in routes),
        "routes: %s" % text(stdout)[:500])

    code, stdout, stderr = run_pam(["exec", fixture("hello.php")])
    _ok(code, stdout, stderr, "exec")
    eq(text(stdout), "Hello from PHP!\n", "exec stdout")

    code, stdout, stderr = run_pam(["--help"])
    _ok(code, stdout, stderr, "--help")
    help_text = text(stderr)
    for needle in ("PHP ALWAYS IN MEMORY", "benchmark"):
        ensure(needle in help_text, "pam --help: %r not in stderr: %s" % (needle, help_text[:1500]))
    ensure("\x1b[" not in help_text, "captured help must not contain ANSI escapes")

    checks = (
        (["help", "start"], ("PAM / START", "--admin-address IP:PORT", "$ pam start index.php --workers 4")),
        (["help", "octane:start"], ("PAM / OCTANE:START", "--host ADDRESS")),
        (["help", "plan"], ("PAM / PLAN", "without starting the daemon")),
        (["init", "--help"], ("native-ui, or product", "--template native-ui")),
        (["help", "timeline"], ("Chrome Trace Event JSON",)),
    )
    for arguments, needles in checks:
        code, stdout, stderr = run_pam(arguments)
        _ok(code, stdout, stderr, " ".join(arguments))
        for needle in needles:
            ensure(needle in text(stderr), "pam %s: %r not in %s" % (" ".join(arguments), needle, text(stderr)[:800]))

    code, stdout, stderr = run_pam(["--version"])
    _ok(code, stdout, stderr, "--version")
    ensure(text(stdout).startswith("pam "), text(stdout))
    ensure(len(text(stdout).splitlines()) == 1, "--version printed more than the version: %r" % text(stdout))

    # --verbose adds the license and where the install keeps the third-party
    # notices (card #533); a build layout may not have them yet.
    code, stdout, stderr = run_pam(["--version", "--verbose"])
    _ok(code, stdout, stderr, "--version --verbose")
    lines = text(stdout).splitlines()
    ensure(len(lines) == 3 and lines[0].startswith("pam ") and lines[1] == "license: Apache-2.0", text(stdout))
    notices = os.path.join(os.path.dirname(os.path.dirname(os.path.realpath(lib.BIN))), "share", "pam",
                           "THIRD-PARTY-NOTICES")
    expected = "third-party notices: " + notices
    ensure(lines[2] == expected if os.access(notices, os.R_OK) else lines[2] == expected + " (missing from this install)",
           "%r, expected the notices at %s" % (lines[2], notices))


@test
def exports_a_bounded_redacted_cross_surface_timeline(context):
    directory = _temp_dir(context, "timeline-export")
    os.mkdir(directory)
    snapshot = os.path.join(directory, "native-snapshot.json")
    output = os.path.join(directory, "native-trace.json")
    _write(snapshot,
           '{"schemaVersion":1,"surfaceCode":2,"capturedAtUnixMs":1234,"timeline":[{"kindCode":5,"durationMicros":42,'
           '"failed":false,"methodCode":1,"statusCode":204,"requestBytes":0,"responseBytes":17,'
           '"label":"private-label","url":"https://secret.example/private"}]}')
    code, stdout, stderr = run_pam(["timeline", snapshot, "--output", output])
    _ok(code, stdout, stderr, "timeline")
    trace = _read(output)
    for needle in ('"traceEvents"', "native.network", '"method_code": 1', '"status_code": 204',
                   '"response_bytes": 17'):
        ensure(needle in trace, "%r not in %s" % (needle, trace[:800]))
    ensure("private-label" not in trace, "the trace leaks the label")
    ensure("secret.example" not in trace, "the trace leaks the URL")
    code, _, _ = run_pam(["timeline", snapshot, "--output", output])
    ensure(code != 0, "timeline evidence must not be overwritten")


@test
def product_commands_are_not_compiled_into_the_runtime_catalog(context):
    code, stdout, stderr = run_pam(["catalog", "--json"])
    _ok(code, stdout, stderr)
    names = [c.get("name") for c in _json(stdout)["commands"] if isinstance(c.get("name"), str)]
    ensure("desktop" not in names, "desktop is in the catalog")
    ensure("registry" not in names, "registry is in the catalog")


@test
def rejects_unbounded_top_lag_warning_thresholds_before_connecting(context):
    for value in ("0", "60001", "invalid"):
        code, _, stderr = run_pam(["top", "http://127.0.0.1:9", "--lag-warn-ms", value])
        ensure(code != 0, "--lag-warn-ms %s accepted" % value)
        ensure("lag-warn-ms" in text(stderr), text(stderr))


@test
def accepts_top_json_before_or_after_the_admin_url(context):
    for arguments in (["top", "--json", "--iterations", "0", "http://127.0.0.1:9"],
                      ["top", "http://127.0.0.1:9", "--json", "--iterations", "0"]):
        code, _, stderr = run_pam(arguments)
        ensure(code != 0, "%r succeeded" % arguments)
        ensure("must be positive" in text(stderr), "%r: %s" % (arguments, text(stderr)))
        ensure("unknown top option" not in text(stderr), "%r: %s" % (arguments, text(stderr)))


@test
def doctor_uses_embed_without_requiring_a_php_cli(context):
    code, stdout, stderr = _run_direct(["doctor", fixture("hello.php")], env={"PATH": "/pam-doctor-no-system-tools"})
    _ok(code, stdout, stderr, "pam doctor")
    report = text(stdout)
    ensure("[ok] PHP Embed version:" in report, report)
    ensure("PHP CLI comparison unavailable" in report and "Pam uses PHP Embed directly" in report, report)


@test
def exposes_structured_doctor_and_offline_update_checks(context):
    code, stdout, stderr = run_pam(["doctor", fixture("hello.php"), "--json"])
    _ok(code, stdout, stderr, "doctor --json")
    report = _json(stdout)
    for key, value in (("schema", 1), ("schemaVersion", 1), ("resultCode", 1), ("healthy", True)):
        eq(report.get(key), value, key)
    ensure(isinstance(report.get("target"), str), "target: %r" % report.get("target"))
    action = report["nextActions"][0]
    eq(action.get("actionCode"), 1, "nextActions[0].actionCode")
    eq(action["arguments"][0], report["target"], "nextActions[0].arguments[0]")
    ensure("hello.php" in action.get("command", ""), "nextActions[0].command: %r" % action.get("command"))
    ensure("PHP Embed version" in report.get("diagnostics", ""), "diagnostics: %r" % report.get("diagnostics"))
    code, stdout, stderr = run_pam(["self-update", "v" + _pam_version(), "--check"])
    _ok(code, stdout, stderr, "self-update --check")
    ensure("is up to date" in text(stdout), text(stdout))


@test
def exposes_the_exact_versioned_doctor_schema_offline(context):
    code, stdout, stderr = run_pam(["doctor", "--schema"])
    _ok(code, stdout, stderr, "doctor --schema")
    schema = _json(stdout)
    eq(schema.get("$schema"), "https://json-schema.org/draft/2020-12/schema", "$schema")
    eq(schema["properties"]["schemaVersion"].get("const"), 1, "schemaVersion const")
    eq(schema["properties"]["resultCode"].get("enum"), [1, 2], "resultCode enum")
    eq(schema["$defs"]["action"]["properties"]["actionCode"].get("enum"), [1, 2, 3], "actionCode enum")
    eq(schema.get("additionalProperties"), False, "additionalProperties")
    for arguments in (["doctor", "--schema", "--json"], ["doctor", "--schema", "--ci"], ["doctor", "--schema", "."]):
        code, _, stderr = run_pam(arguments)
        ensure(code != 0, "%r succeeded" % arguments)
        ensure("doctor --schema must be used alone" in text(stderr), "%r: %s" % (arguments, text(stderr)))


# Ed25519 (RFC 8032 reference arithmetic): the Rust test signed with
# ed25519-dalek; Python's stdlib has no Ed25519.
_P = 2 ** 255 - 19
_L = 2 ** 252 + 27742317777372353535851937790883648493
_D = -121665 * pow(121666, _P - 2, _P) % _P
_SQRT_M1 = pow(2, (_P - 1) // 4, _P)


def _ed_add(a, b):
    x = (a[1] - a[0]) * (b[1] - b[0]) % _P
    y = (a[1] + a[0]) * (b[1] + b[0]) % _P
    c = 2 * a[3] * b[3] * _D % _P
    d = 2 * a[2] * b[2] % _P
    e, f, g, h = y - x, d - c, d + c, y + x
    return (e * f % _P, g * h % _P, f * g % _P, e * h % _P)


def _ed_mul(scalar, point):
    result = (0, 1, 1, 0)
    while scalar > 0:
        if scalar & 1:
            result = _ed_add(result, point)
        point = _ed_add(point, point)
        scalar >>= 1
    return result


def _ed_base():
    y = 4 * pow(5, _P - 2, _P) % _P
    x2 = (y * y - 1) * pow(_D * y * y + 1, _P - 2, _P) % _P
    x = pow(x2, (_P + 3) // 8, _P)
    if (x * x - x2) % _P:
        x = x * _SQRT_M1 % _P
    if x & 1:
        x = _P - x
    return (x, y, 1, x * y % _P)


def _ed_compress(point):
    inverse = pow(point[2], _P - 2, _P)
    x, y = point[0] * inverse % _P, point[1] * inverse % _P
    return (y | ((x & 1) << 255)).to_bytes(32, "little")


def _ed_expand(seed):
    digest = hashlib.sha512(seed).digest()
    scalar = int.from_bytes(digest[:32], "little")
    scalar &= (1 << 254) - 8
    scalar |= 1 << 254
    return scalar, digest[32:]


def _ed_public(seed):
    return _ed_compress(_ed_mul(_ed_expand(seed)[0], _ed_base()))


def _ed_sign(seed, message):
    scalar, prefix = _ed_expand(seed)
    public = _ed_compress(_ed_mul(scalar, _ed_base()))
    nonce = int.from_bytes(hashlib.sha512(prefix + message).digest(), "little") % _L
    commitment = _ed_compress(_ed_mul(nonce, _ed_base()))
    challenge = int.from_bytes(hashlib.sha512(commitment + public + message).digest(), "little") % _L
    return commitment + ((nonce + challenge * scalar) % _L).to_bytes(32, "little")


def _serde_pretty(value):
    return json.dumps(value, sort_keys=True, indent=2, ensure_ascii=False).encode("utf-8")


@test
def verifies_signed_clean_host_distribution_evidence_offline(context):
    directory = _temp_dir(context, "distribution-evidence")
    artifact = os.path.join(directory, "files/pam.tar.zst")
    baseline_artifact = os.path.join(directory, "files/pam-baseline.tar.zst")
    inventory = os.path.join(directory, "files/sbom.spdx.json")
    provenance_inventory = os.path.join(directory, "files/provenance.sha256")
    provenance_bundle = os.path.join(directory, "attestations/bundle.json")
    _write(artifact, b"immutable-package")
    _write(baseline_artifact, b"immutable-baseline")
    _write(inventory, b'{"spdxVersion":"SPDX-2.3"}')
    _write(provenance_bundle, b"signed attestation fixture")
    _write(provenance_inventory, "%s  attestations/bundle.json\n" % sha256_hex(b"signed attestation fixture"))
    artifact_bytes = _read(artifact, True)
    baseline_bytes = _read(baseline_artifact, True)
    inventory_bytes = _read(inventory, True)
    provenance_bytes = _read(provenance_inventory, True)
    seed = bytes([17] * 32)
    public = _ed_public(seed)

    def sign(manifest):
        manifest.pop("manifestSignature", None)
        manifest["manifestSignature"] = base64.b64encode(_ed_sign(seed, serde_compact(manifest))).decode()

    def entry(path, data):
        return {"path": path, "sha256": sha256_hex(data), "bytes": len(data)}

    manifest = {
        "schemaVersion": 1, "surfaceCode": 1, "platformCode": 1, "architectureCode": 1, "packageCode": 1,
        "revision": "0123456789abcdef0123456789abcdef01234567",
        "baselineRevision": "89abcdef0123456789abcdef0123456789abcdef",
        "hostImage": "ubuntu-24.04@sha256:fixture",
        "generatedAtUnixMs": 1800000000000,
        "artifact": entry("files/pam.tar.zst", artifact_bytes),
        "baselineArtifact": entry("files/pam-baseline.tar.zst", baseline_bytes),
        "dependencyInventory": entry("files/sbom.spdx.json", inventory_bytes),
        "provenanceInventory": entry("files/provenance.sha256", provenance_bytes),
        "installedBytes": 4096, "launchMillis": 30, "firstSuccessMillis": 45,
        "signingIdentitySha256": sha256_hex(public),
        "signingPublicKey": base64.b64encode(public).decode(),
        "checks": [{"checkCode": c, "resultCode": 1, "durationMillis": c * 10} for c in range(1, 8)],
    }
    sign(manifest)
    manifest_path = os.path.join(directory, "distribution.json")
    _write(manifest_path, _serde_pretty(manifest))

    code, stdout, stderr = run_pam(["distribution:verify", manifest_path, "--json"])
    _ok(code, stdout, stderr, "distribution:verify")
    result = _json(stdout)
    for key in ("schemaVersion", "resultCode", "surfaceCode", "platformCode", "packageCode"):
        eq(result.get(key), 1, key)
    eq(result.get("signingIdentitySha256"), manifest["signingIdentitySha256"], "signingIdentitySha256")

    _write(provenance_bundle, b"tampered attestation fixture")
    code, _, stderr = run_pam(["distribution:verify", manifest_path])
    ensure(code != 0, "tampered provenance verified")
    ensure("provenance entry SHA-256 mismatch" in text(stderr), text(stderr))
    _write(provenance_bundle, b"signed attestation fixture")

    draft = dict(manifest)
    for field in ("signingIdentitySha256", "signingPublicKey", "manifestSignature"):
        draft.pop(field)
    draft_path = os.path.join(directory, "draft.json")
    key_path = os.path.join(directory, "evidence.key")
    signed_path = os.path.join(directory, "signed-by-pam.json")
    _write(draft_path, _serde_pretty(draft))
    _write(key_path, base64.b64encode(seed).decode(), 0o600)
    code, stdout, stderr = run_pam(["distribution:sign", draft_path, "--key", key_path, "--output", signed_path])
    _ok(code, stdout, stderr, "distribution:sign")
    produced = _read(signed_path, True)
    ensure(seed not in produced, "the signed manifest holds the private key")
    eq(_json(produced).get("signingIdentitySha256"), manifest["signingIdentitySha256"], "produced identity")
    code, stdout, stderr = run_pam(["distribution:verify", signed_path])
    _ok(code, stdout, stderr, "verify the pam-signed manifest")
    code, _, stderr = run_pam(["distribution:sign", draft_path, "--key", key_path, "--output", signed_path])
    ensure(code != 0, "distribution:sign overwrote its output")
    ensure("refusing to overwrite" in text(stderr), text(stderr))
    os.chmod(key_path, 0o644)
    code, _, stderr = run_pam(["distribution:sign", draft_path, "--key", key_path, "--output",
                               os.path.join(directory, "insecure.json")])
    ensure(code != 0, "a world-readable key was accepted")
    ensure("permissions" in text(stderr), text(stderr))

    signed_manifest = json.loads(json.dumps(manifest))
    manifest["installedBytes"] = 8192
    _write(manifest_path, serde_compact(manifest))
    code, _, stderr = run_pam(["distribution:verify", manifest_path])
    ensure(code != 0, "a forged manifest verified")
    ensure("manifestSignature did not verify" in text(stderr), text(stderr))
    manifest = signed_manifest
    _write(manifest_path, serde_compact(manifest))

    _write(artifact, b"tampered-package")
    code, _, stderr = run_pam(["distribution:verify", manifest_path])
    ensure(code != 0, "a tampered artifact verified")
    ensure("byte size does not match" in text(stderr), text(stderr))
    _write(artifact, artifact_bytes)

    manifest["artifact"]["path"] = "../outside.tar.zst"
    sign(manifest)
    _write(manifest_path, serde_compact(manifest))
    code, _, stderr = run_pam(["distribution:verify", manifest_path])
    ensure(code != 0, "a traversal path verified")
    ensure("canonical relative path" in text(stderr), text(stderr))

    manifest["artifact"]["path"] = "files/pam.tar.zst"
    manifest["checks"][6]["resultCode"] = 2
    sign(manifest)
    _write(manifest_path, serde_compact(manifest))
    code, _, stderr = run_pam(["distribution:verify", manifest_path])
    ensure(code != 0, "a failed gate verified")
    ensure("did not pass" in text(stderr), text(stderr))


@test
def validates_doctor_reports_offline_and_rejects_tampering(context):
    directory = _temp_dir(context, "doctor-contract")
    os.makedirs(directory)
    report_path = os.path.join(directory, "doctor.json")
    code, doctor, stderr = run_pam(["doctor", fixture("hello.php"), "--json"])
    _ok(code, doctor, stderr, "doctor --json")
    _write(report_path, doctor)
    code, stdout, stderr = run_pam(["doctor", "--validate", report_path])
    _ok(code, stdout, stderr, "doctor --validate")

    report = _json(doctor)
    report["unexpected"] = True
    _write(report_path, serde_compact(report))
    code, _, stderr = run_pam(["doctor", "--validate", report_path])
    ensure(code != 0, "an unknown field validated")
    ensure("fields do not match" in text(stderr), text(stderr))

    report.pop("unexpected")
    report["healthy"] = False
    _write(report_path, serde_compact(report))
    code, _, stderr = run_pam(["doctor", "--validate", report_path])
    ensure(code != 0, "an inconsistent report validated")
    ensure("inconsistent" in text(stderr), text(stderr))

    _write(report_path, b" " * (1024 * 1024 + 1))
    code, _, stderr = run_pam(["doctor", "--validate", report_path])
    ensure(code != 0, "an oversized report validated")
    ensure("1048576-byte" in text(stderr), text(stderr))

    real = os.path.join(directory, "real.json")
    link = os.path.join(directory, "linked.json")
    _write(real, doctor)
    os.symlink(real, link)
    code, _, stderr = run_pam(["doctor", "--validate", link])
    ensure(code != 0, "a symlinked report validated")
    ensure("non-symlink" in text(stderr), text(stderr))


@test
def doctor_reports_project_target_paths_and_reclaimable_artifacts(context):
    directory = _temp_dir(context, "doctor-project-context")
    _write(os.path.join(directory, "pam.json"), '{"schema":1,"type":5,"name":"doctor-fixture","version":"0.1.0"}')
    _write(os.path.join(directory, "target/debug/cache.bin"), bytes(64))
    code, stdout, stderr = run_pam(["doctor", "--json"], cwd=directory)
    _ok(code, stdout, stderr, "doctor --json")
    report = _json(stdout)
    project = report["project"]
    eq(project.get("typeCode"), 5, "project.typeCode")
    eq(project.get("typeLabel"), "PAM Runtime", "project.typeLabel")
    eq(project["developmentArtifacts"].get("bytes"), 64, "developmentArtifacts.bytes")
    eq(project["developmentArtifacts"].get("files"), 1, "developmentArtifacts.files")
    ensure(any(e.get("path") == "target" for e in project["developmentArtifacts"]["entries"]),
           "entries: %r" % project["developmentArtifacts"]["entries"])
    ensure(str(project["paths"].get("manifest")).endswith("pam.json"), "paths.manifest: %r" % project["paths"])
    eq(report["nextActions"][0].get("arguments"), ["dev"], "nextActions[0].arguments")
    eq(report["nextActions"][0].get("verificationCommand"), "pam doctor --json", "nextActions[0].verificationCommand")
    report_path = os.path.join(directory, "doctor-report.json")
    _write(report_path, stdout)
    code, out, stderr = run_pam(["doctor", "--validate", report_path])
    _ok(code, out, stderr, "doctor --validate")


@test
def info_reports_runtime_target_artifacts_without_changing_the_legacy_native_field(context):
    directory = _temp_dir(context, "info-runtime-artifacts")
    _write(os.path.join(directory, "pam.json"), '{"schema":1,"type":5,"name":"runtime-fixture","version":"0.1.0"}')
    _write(os.path.join(directory, "target/debug/cache.bin"), bytes(64))
    code, stdout, stderr = run_pam(["info", "--json"], cwd=directory)
    _ok(code, stdout, stderr, "info --json")
    report = _json(stdout)
    eq(report.get("type"), 5, "type")
    eq(report["developmentArtifacts"].get("exists"), False, "developmentArtifacts.exists")
    eq(report["developmentArtifacts"].get("bytes"), 0, "developmentArtifacts.bytes")
    eq(report["artifactFootprint"].get("bytes"), 64, "artifactFootprint.bytes")
    eq(report["artifactFootprint"].get("files"), 1, "artifactFootprint.files")
    eq(report["artifactFootprint"].get("complete"), True, "artifactFootprint.complete")
    ensure(any(e.get("path") == "target" for e in report["artifactFootprint"]["entries"]),
           "entries: %r" % report["artifactFootprint"]["entries"])


def _init(context, name, extra, label=None):
    directory = _temp_dir(context, name)
    code, stdout, stderr = run_pam(["init", directory] + list(extra))
    _ok(code, stdout, stderr, label or "pam init %s" % " ".join(extra))
    return directory, stdout


@test
def initializes_a_project_without_overwriting_files(context):
    directory, _ = _init(context, "init-test", ["--template", "api", "--no-install", "--no-interaction"])
    for name in ("composer.json", "index.php", ".gitignore", ".env.example", "phpunit.xml",
                 "tests/ApplicationTest.php", "routes.php", "app/Controllers/PingController.php",
                 "tests/TestCase.php"):
        ensure(os.path.isfile(os.path.join(directory, name)), "%s is missing" % name)
    manifest = _read(os.path.join(directory, "composer.json"))
    ensure('"pushinbr/nimbus"' in manifest, manifest)
    data = json.loads(manifest)
    eq(data.get("description"), "A PHP application powered by the PAM runtime.", "description")
    eq(data.get("license"), "proprietary", "license")
    eq(data["require"].get("pushinbr/nimbus"), "^0.8", "pushinbr/nimbus")
    eq(data["require-dev"].get("laravel/pint"), "^1.30", "laravel/pint")
    eq(data["require-dev"].get("fakerphp/faker"), "^1.24", "fakerphp/faker")
    eq(data["require"].get("pushinbr/arcano"), "^0.2.9", "pushinbr/arcano")
    ensure(os.path.isdir(os.path.join(directory, "database/migrations")), "database/migrations is missing")
    eq(data["require-dev"].get("psy/psysh"), "^0.12", "psy/psysh")
    bootstrap = _read(os.path.join(directory, "bootstrap/app.php"))
    ensure("return $app;" in bootstrap and "listen(" not in bootstrap, bootstrap)
    ensure("require __DIR__ . '/bootstrap/app.php'" in _read(os.path.join(directory, "index.php")), "index.php")
    ensure("vendor/pushinbr/nimbus/bin/nimbus" in _read(os.path.join(directory, "bin/nimbus")), "bin/nimbus")
    code, _, stderr = run_pam(["init", directory])
    ensure(code != 0, "pam init overwrote a non-empty directory")
    ensure("is not empty" in text(stderr), text(stderr))


@test
def initializes_the_web_starter_with_login_views_and_tests(context):
    directory, _ = _init(context, "init-web", ["--template", "web", "--no-install", "--no-interaction"])
    for name in ("index.php", "routes.php", "bootstrap/app.php", "bin/migrate", "app/Models/User.php",
                 "app/Controllers/LoginController.php", "app/Controllers/RegisterController.php",
                 "app/Controllers/PasswordResetController.php", "resources/views/components/layout.nim.php",
                 "resources/views/auth/login.nim.php", "resources/views/auth/register.nim.php",
                 "resources/views/auth/forgot-password.nim.php", "resources/views/dashboard.nim.php",
                 "lang/pt_BR/auth.php", "lang/en/auth.php", "tests/Feature/AuthenticationTest.php",
                 "tests/Feature/RegistrationTest.php", "phpunit.xml", ".env"):
        ensure(os.path.isfile(os.path.join(directory, name)), "%s is missing" % name)
    migrations = os.listdir(os.path.join(directory, "database/migrations"))
    eq(len(migrations), 1, "migrations %r" % migrations)
    ensure(migrations[0].endswith("_0_0_default_create_users.php"), migrations[0])
    manifest = _read_json(os.path.join(directory, "composer.json"))
    eq(manifest["require"].get("pushinbr/nimbus"), "^0.8", "pushinbr/nimbus")
    eq(manifest["require"].get("symfony/translation"), "^7.3", "symfony/translation")
    eq(manifest["require"].get("pushinbr/nimbus-view"), "^0.8", "pushinbr/nimbus-view")
    eq(manifest["require"].get("symfony/mailer"), "^7.3", "symfony/mailer")
    environment = _read(os.path.join(directory, ".env"))
    ensure("APP_KEY=base64:" in environment, ".env has no APP_KEY")
    # The PAM is English everywhere; Portuguese is one line away (APP_LOCALE=pt_BR).
    ensure("\nAPP_LOCALE=en\n" in environment, ".env does not default to English: %s" % environment)
    eq(_read_json(os.path.join(directory, "pam.json")).get("type"), 1, "pam.json type")
    layout = _read(os.path.join(directory, "resources/views/components/layout.nim.php"))
    ensure("radial-gradient" not in layout and "conic-gradient" not in layout, "layout uses gradients")

    socket_directory = _temp_dir(context, "init-web-socket")
    code, _, _ = run_pam(["init", socket_directory, "--template", "web", "--socket", "--no-install"])
    ensure(code != 0, "--template web --socket was accepted")
    scratch = _temp_dir(context, "init-unknown-cwd")
    os.makedirs(scratch)
    _, _, stderr = run_pam(["init", "x", "--template", "webapp"], cwd=scratch)
    ensure("raw, api, web, laravel" in text(stderr), text(stderr))

    code, stdout, stderr = run_pam(["deploy:remote", "deploy@app.example.com", "--dry-run"], cwd=directory)
    _ok(code, stdout, stderr, "deploy:remote --dry-run")
    plan = text(stdout)
    for needle in ("--exclude=/vendor/", "composer install --no-dev --optimize-autoloader", "exec bin/migrate"):
        ensure(needle in plan, "%r not in %s" % (needle, plan))


@test
def initializes_raw_and_socket_presets_without_composer(context):
    raw, _ = _init(context, "init-raw", ["--template", "raw", "--socket", "--no-install"])
    ensure(not os.path.exists(os.path.join(raw, "composer.json")), "raw preset wrote composer.json")
    ensure("Pam\\WS\\Server" in _read(os.path.join(raw, "index.php")), "raw index.php")
    api, _ = _init(context, "init-api-socket", ["--template", "api", "--socket", "--no-install"])
    manifest = _read(os.path.join(api, "composer.json"))
    ensure("pushinbr/pam-socket" in manifest, manifest)
    data = json.loads(manifest)
    eq(data["require"].get("pushinbr/nimbus"), "^0.8", "pushinbr/nimbus")
    eq(data["require"].get("pushinbr/pam-socket"), "^1.1", "pushinbr/pam-socket")


@test
def initializes_mobile_with_tree_default_and_pam_components_enabled(context):
    directory, _ = _init(context, "init-mobile", ["--template", "mobile", "--no-install", "--no-interaction"])
    manifest = _read(os.path.join(directory, "composer.json"))
    data = json.loads(manifest)
    entry = _read(os.path.join(directory, "index.php"))
    hello = _read(os.path.join(directory, "src/Hello.php"))
    ensure(data["require"].get("pushinbr/pam-native") == "^1.0" or data["require"].get("pam/native") == "^1.0",
           "require: %r" % data["require"])
    eq(data["config"]["platform"].get("php"), "8.5.0", "config.platform.php")
    ensure("pushinbr/pam-native-ui" not in manifest, manifest)
    ensure("App::components(__DIR__.'/src'" in entry and "App::run(new Hello())" in entry, entry)
    ensure("public function render(): Element" in hello and "Screen::make(" in hello, hello)
    ensure(not os.path.exists(os.path.join(directory, "resources/native/screens/hello.pam")), "hello.pam exists")
    _ensure_native_screen_test(directory)


def _ensure_native_screen_test(directory):
    # The generated test renders the first screen (board #800); a manifest
    # check alone passed with a broken tag, handler or p-model.
    screen_test = _read(os.path.join(directory, "tests/HelloTest.php"))
    for needle in ("App::components(dirname(__DIR__).'/src', dirname(__DIR__).'/.pam-native/components');",
                   "PluginManager::boot(dirname(__DIR__));", "Testing\\mount(Hello::class)"):
        ensure(needle in screen_test, "%r not in tests/HelloTest.php" % needle)


@test
def initializes_mobile_with_the_official_ui_and_single_file_components(context):
    directory, _ = _init(context, "init-mobile-ui", ["--template", "mobile-ui", "--no-install", "--no-interaction"])
    manifest = _read(os.path.join(directory, "composer.json"))
    data = json.loads(manifest)
    entry = _read(os.path.join(directory, "index.php"))
    hello = _read(os.path.join(directory, "src/Hello.pam"))
    ensure(data["require"].get("pushinbr/pam-native") == "^1.53.9"
           or (data["require"].get("pam/native") == "^1.53.9"
               and (data.get("replace") or {}).get("pushinbr/pam-native") == _pam_version()),
           "require=%r replace=%r" % (data["require"], data.get("replace")))
    ensure('"pushinbr/pam-native-ui": "^2.2"' in manifest, manifest)
    ensure(not data.get("repositories"), "a community starter should resolve the published Native packages")
    eq(data["config"]["platform"].get("php"), "8.5.0", "config.platform.php")
    ensure("PamUI" not in entry and "App::run(App::make(Hello::class))" in entry, entry)
    for needle in ("#[State]", "<p-screen title=\"", "<p-text-field p-model=\"$name\"",
                   "<p-btn label=\"Native taps: {{ $count }}\" block=\"true\" @press=\"increment\" />"):
        ensure(needle in hello, "%r not in %s" % (needle, hello))
    ensure('"defaultMode": "system"' in _read(os.path.join(directory, "pam-native.json")), "pam-native.json")
    for needle in ("<PamUIProvider", "<Heading", "<ButtonText"):
        ensure(needle not in hello, "%r in %s" % (needle, hello))
    _ensure_native_screen_test(directory)


@test
def starter_is_refused_outside_the_official_ui(context):
    # Only native-ui (also inside a product) builds a starter screen; elsewhere
    # --starter used to be dropped without a word (#659).
    for template in ("native", "api", "web", "raw", "desktop"):
        directory = _temp_dir(context, "init-starter-" + template)
        code, stdout, stderr = run_pam(["init", directory, "--template", template, "--starter", "chat",
                                        "--no-install", "--no-interaction"])
        eq(code, 70, "pam init --template %s --starter chat exit code" % template)
        ensure("[PAM-E005] --starter applies to --template native-ui or product" in text(stderr),
               "%s: %s" % (template, text(stderr)))
        ensure(not os.path.exists(directory), "pam init --template %s --starter chat created files" % template)
    directory, _ = _init(context, "init-starter-native-ui",
                         ["--template", "native-ui", "--starter", "chat", "--no-install", "--no-interaction"])
    eq(_read_json(os.path.join(directory, "pam.json"))["native"].get("starter"), 5, "native-ui native.starter")


@test
def interactive_core_native_init_does_not_ask_for_a_starter(context):
    import pty
    import select
    directory = _temp_dir(context, "init-native-interactive")
    master, slave = pty.openpty()
    process = subprocess.Popen([lib.BIN, "init", directory, "--template", "native", "--no-install"],
                               stdin=slave, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    os.close(slave)
    # Application name, application ID, platforms: a starter prompt would take
    # "android" and fail with "invalid mobile starter choice".
    os.write(master, b"My App\napp.pam.myapp\nandroid\n")
    try:
        stdout, stderr = process.communicate(timeout=60)
    finally:
        os.close(master)
    _ok(process.returncode, stdout, stderr, "interactive pam init --template native")
    ensure(b"Starter" not in stdout, "the core native preset asked for a starter: %s" % text(stdout))
    manifest = _read_json(os.path.join(directory, "pam.json"))
    eq(manifest["native"], {"applicationId": "app.pam.myapp", "platforms": [1]}, "pam.json native")


@test
def every_mobile_ui_starter_uses_the_two_x_component_contract(context):
    for starter in ("blank", "tabs", "auth", "ecommerce", "chat", "showcase"):
        directory, _ = _init(context, "init-mobile-ui-" + starter,
                             ["--template", "native-ui", "--starter", starter, "--no-install", "--no-interaction"],
                             "starter " + starter)
        hello = _read(os.path.join(directory, "src/Hello.pam"))
        ensure("<p-screen" in hello, "starter %s" % starter)
        ensure("p-model=\"" in hello, "starter %s binds an input" % starter)
        for needle in ("<AppScreen", "class=\"w-full", "<PamUIProvider", "<Heading", "<ButtonText", "<VStack",
                       "<Card"):
            ensure(needle not in hello, "starter %s: %r" % (starter, needle))
        remove(directory)


def _contrast_ratio(foreground, background):
    def luminance(color):
        def linear(channel):
            return channel / 12.92 if channel <= 0.04045 else ((channel + 0.055) / 1.055) ** 2.4
        return 0.2126 * linear(color[0]) + 0.7152 * linear(color[1]) + 0.0722 * linear(color[2])

    first, second = luminance(foreground), luminance(background)
    return (max(first, second) + 0.05) / (min(first, second) + 0.05)


@test
def initializes_a_bounded_cross_surface_product_workspace(context):
    directory, _ = _init(context, "init-product", ["--template", "product", "--no-install", "--no-interaction"])
    path = lambda name: os.path.join(directory, name)  # noqa: E731
    root = _read_json(path("pam.json"))
    eq(root.get("type"), 6, "pam.json type")
    eq(root["workspace"].get("surfaceCodes"), [1, 2, 3], "surfaceCodes")
    eq(root["workspace"].get("contractPath"), "packages/contracts", "contractPath")
    eq(root["workspace"].get("designTokenPath"), "packages/contracts/design-tokens.json", "designTokenPath")
    ensure("/dist/" in _read(path(".gitignore")), ".gitignore")
    code, stdout, stderr = run_pam(["info", "--json"], cwd=directory)
    _ok(code, stdout, stderr, "info --json")
    info = _json(stdout)
    eq(info.get("type"), 6, "info type")
    eq(info.get("typeLabel"), "PAM Product", "info typeLabel")

    source = lambda name: _read(path("packages/contracts/src/%s.php" % name))  # noqa: E731
    expectations = {
        "ProductSurface": ("case Server = 1;", "case Native = 2;", "case Desktop = 3;"),
        "ReadinessState": ("case Operational = 1;", "case Degraded = 2;", "case Offline = 3;"),
        "ContractVersion": ("case V1 = 1;",),
        "ProductMutationKind": ("case CheckIn = 1;",),
        "MutationResultState": ("case Accepted = 1;",),
        "MutationDeliveryState": ("case Delivered = 1;", "case Queued = 2;"),
        "ProductSnapshot": ("public static function fromArray(array $payload): self", "ContractVersion::tryFrom",
                            "'versionCode' => $this->version->value", "'surfaceCode' => $this->surface->value",
                            "'stateCode' => $this->state->value"),
    }
    for name, needles in expectations.items():
        content = source(name)
        for needle in needles:
            ensure(needle in content, "%s: %r missing" % (name, needle))
    contract_test = _read(path("packages/contracts/tests/contract.php"))
    ensure("function expect(bool $condition, string $message): void" in contract_test, "contract.php expect()")
    ensure("assert(" not in contract_test, "contract.php uses assert(")
    snapshot_schema = _read_json(path("packages/contracts/schema/product-snapshot.schema.json"))
    eq(snapshot_schema.get("additionalProperties"), False, "snapshot additionalProperties")
    eq(snapshot_schema["properties"]["versionCode"].get("const"), 1, "versionCode const")
    eq(snapshot_schema["properties"]["surfaceCode"].get("enum"), [1, 2, 3], "surfaceCode enum")
    mutation_schema = _read_json(path("packages/contracts/schema/product-mutation.schema.json"))
    eq(mutation_schema.get("additionalProperties"), False, "mutation additionalProperties")
    eq(mutation_schema["properties"]["mutationKindCode"].get("const"), 1, "mutationKindCode const")
    tokens = _read_json(path("packages/contracts/design-tokens.json"))
    token_schema = _read_json(path("packages/contracts/schema/product-design-tokens.schema.json"))
    eq(token_schema.get("additionalProperties"), False, "token schema additionalProperties")
    eq(tokens.get("schemaVersion"), 1, "tokens schemaVersion")
    eq(tokens["themes"][0].get("modeCode"), 1, "themes[0].modeCode")
    eq(tokens["themes"][1].get("modeCode"), 2, "themes[1].modeCode")
    eq(tokens.get("minimumTouchTarget"), 48, "minimumTouchTarget")
    eq(tokens.get("motionMs"), [150, 240, 360], "motionMs")
    eq(tokens.get("spacing"), [4, 8, 12, 16, 24, 32, 48], "spacing")

    def color(theme, role):
        value = tokens["themes"][theme]["colors"][role]
        return [int(value[offset:offset + 2], 16) / 255.0 for offset in (1, 3, 5)]

    for theme in (0, 1):
        for foreground, background in (("foreground", "background"), ("mutedForeground", "background"),
                                       ("onPrimary", "primary")):
            ratio = _contrast_ratio(color(theme, foreground), color(theme, background))
            ensure(ratio >= 4.5, "theme %d %s on %s has insufficient contrast: %.2f:1"
                   % (theme, foreground, background, ratio))
    ensure("Theme modes must use sequential integer codes." in contract_test, "contract.php theme message")
    ensure("Touch targets must remain accessible." in contract_test, "contract.php touch message")
    code, stdout, stderr = run_pam([path("packages/contracts/tests/contract.php")])
    _ok(code, stdout, stderr, "contract.php")
    eq(text(stdout), "Cross-surface product contract verified.\n", "contract.php stdout")

    for application in ("server", "native", "desktop"):
        manifest = _read_json(path("apps/%s/composer.json" % application))
        eq(manifest["require"].get("app/product-contracts"), "^1.0", application + " app/product-contracts")
        ensure(any(r.get("type") == "path" and r.get("url") == "../../packages/contracts"
                   and (r.get("options") or {}).get("symlink") is False for r in manifest["repositories"]),
               "%s repositories: %r" % (application, manifest["repositories"]))
    server_entry = _read(path("apps/server/index.php"))
    server_test = _read(path("apps/server/tests/ApplicationTest.php"))
    for needle in ("ProductSurface::Server", "$app->post('/api/check-ins'", "hash_equals($mutation->idempotencyKey, $header)",
                   "ProductMutationReceipt::accepted($mutation)"):
        ensure(needle in server_entry, "server index.php: %r" % needle)
    for needle in ("assertJson(['versionCode' => 1, 'surfaceCode' => 1, 'stateCode' => 1",
                   "assertHeader('cache-control', 'no-store')"):
        ensure(needle in server_test, "server ApplicationTest.php: %r" % needle)
    native_component = _read(path("apps/native/src/Hello.pam"))
    ensure("ProductSurface::Native" in native_component, "Hello.pam ProductSurface::Native")
    # PAM Native UI 2: the contract's design tokens are the app's compile-time theme.
    native_theme = _read(path("apps/native/src/theme.css"))
    ensure(native_theme.startswith("/* Generated from packages/contracts/design-tokens.json"), native_theme[:200])
    for needle in ("    --p-accent: #166534;", "    --p-accent-dark: #4ade80;", "    --p-bg-dark: #0b1120;",
                   "    --p-touch: 48px;"):
        ensure(needle in native_theme, "theme.css: %r" % needle)
    ensure("ProductTheme" not in native_component, "Hello.pam uses ProductTheme")
    # Template expressions read state; a method call there is a boot error.
    ensure("{{ $this->" not in native_component, "Hello.pam calls a method in a template")
    ensure("title=\"{{ $headline }}\"" in native_component and "tone=\"{{ $serverTone }}\"" in native_component,
           "Hello.pam template bindings")
    screen_test = _read(path("apps/native/tests/HelloTest.php"))
    ensure("Testing\\mount(Hello::class)" in screen_test and "PluginManager::boot(dirname(__DIR__))" in screen_test,
           "HelloTest.php")
    ensure(not os.path.exists(path("apps/native/src/ProductTheme.php")), "ProductTheme.php exists")
    eq(_read_json(path("apps/native/pam-native.json"))["theme"].get("tokens"), "src/theme.css", "theme.tokens")
    native_composer = _read_json(path("apps/native/composer.json"))
    eq(native_composer["require"].get("pushinbr/pam-native-ui"), "^2.2", "pushinbr/pam-native-ui")
    eq(native_composer["scripts"].get("theme"), "@php ../../packages/contracts/bin/theme-css.php > src/theme.css",
       "scripts.theme")
    code, stdout, stderr = run_pam([path("packages/contracts/bin/theme-css.php")])
    _ok(code, stdout, stderr, "theme-css.php")
    eq(text(stdout), native_theme, "generated theme")
    for needle in ("use Pam\\Native\\Http\\Http;", "PAM_PRODUCT_SERVER_URL", "strlen($response->body) > 65_536",
                   "ProductSnapshot::fromArray($payload)", "$snapshot->surface !== ProductSurface::Server",
                   "timeoutMs: 5_000", "Server request could not start", "use Pam\\Native\\Sync\\OfflineMutationQueue;",
                   "private const MAX_PENDING_MUTATIONS = 32;",
                   "$this->pendingMutations >= self::MAX_PENDING_MUTATIONS", "Storage::get('product.outbox.v1'",
                   "Storage::set('product.outbox.v1'", "PAM_PRODUCT_MUTATION_URL", "ProductMutation::checkIn($key)",
                   "$this->outbox->retry", "$this->outbox->prune()", "<p-screen", "<p-card", "<p-btn"):
        ensure(needle in native_component, "Hello.pam: %r" % needle)
    for needle in ("<PamUIProvider", "<Heading", "<ButtonText"):
        ensure(needle not in native_component, "Hello.pam has %r" % needle)
    desktop_manifest = _read_json(path("apps/desktop/composer.json"))
    eq(desktop_manifest["require"].get("pushinbr/pam-desktop"), "^2.1", "pushinbr/pam-desktop")
    eq(desktop_manifest["autoload"]["psr-4"].get("App\\"), "src/", "desktop psr-4")
    ensure(not os.path.exists(path("apps/desktop/app.php")), "apps/desktop/app.php exists")
    desktop_screen = _read(path("apps/desktop/src/Screens/Home/HomeScreen.pam.php"))
    for needle in ("extends Component", "ProductSurface::Desktop", "on:press=\"refresh\""):
        ensure(needle in desktop_screen, "HomeScreen.pam.php: %r" % needle)
    # Desktop paints with the same design tokens as Native (#375): src/theme.css, generated from the
    # contract and imported by src/app.css; the screen declares no colors of its own.
    desktop_theme = _read(path("apps/desktop/src/theme.css"))
    ensure(desktop_theme.startswith("/* Generated from packages/contracts/design-tokens.json"), desktop_theme[:200])
    for needle in ("    --accent: #166534;", "    --danger: #b91c1c;", "    --focus: #166534;",
                   "@media (prefers-color-scheme: dark) {", "        --accent: #4ade80;", "        --danger: #fb7185;",
                   "        --focus: #68ded2;"):
        ensure(needle in desktop_theme, "desktop theme.css: %r" % needle)
    eq(desktop_manifest["scripts"].get("theme"),
       "@php ../../packages/contracts/bin/theme-css.php --desktop > src/theme.css", "desktop scripts.theme")
    code, stdout, stderr = run_pam([path("packages/contracts/bin/theme-css.php"), "--desktop"])
    _ok(code, stdout, stderr, "theme-css.php --desktop")
    eq(text(stdout), desktop_theme, "generated desktop theme")
    desktop_css = _read(path("apps/desktop/src/app.css"))
    ensure('@import "theme.css";' in desktop_css, "app.css does not import theme.css")
    for name, content in (("app.css", desktop_css), ("HomeScreen.pam.php", desktop_screen)):
        ensure(not re.search(r"#[0-9A-Fa-f]{3,8}\b", content), "%s declares its own colors" % name)
    for needle in ('class="surface-state {{ $serverTone }}"', "ReadinessState::Offline => ['Offline', 'danger']",
                   "color: var(--danger)", "color: var(--focus)", "color: var(--on-accent)"):
        ensure(needle in desktop_screen, "HomeScreen.pam.php: %r" % needle)
    desktop_service = _read(path("apps/desktop/src/Services/ProductServer.php"))
    for needle in ("ProductSnapshot::fromArray($payload)", "$snapshot->surface !== ProductSurface::Server",
                   "'follow_location' => 0", "file_get_contents($endpoint, false, $context, 0, 65_537)",
                   "['127.0.0.1', 'localhost', '::1']"):
        ensure(needle in desktop_service, "ProductServer.php: %r" % needle)
    for name in ("index.php", "src/Navigation/AppRouter.php", "src/Navigation/AppRoute.php", "src/app.css",
                 "tests/HomeScreenTest.php"):
        ensure(os.path.isfile(path("apps/desktop/" + name)), name)

    for application, artifact, contents in (("server", "product-server.tar.gz", b"server"),
                                            ("native", "product-native.aab", b"native"),
                                            ("desktop", "product-desktop.zip", b"desktop")):
        dist = path("apps/%s/dist" % application)
        _write(os.path.join(dist, artifact), contents)
        _write(os.path.join(dist, artifact + ".sha256"), "ignored sidecar")
    native_shots = path("apps/native/artifacts/screenshots")
    desktop_shots = path("apps/desktop/artifacts/screenshots")
    for name in (path("artifacts"), native_shots, desktop_shots):
        os.makedirs(name, exist_ok=True)
    token_sha256 = sha256_hex(_read(path("packages/contracts/design-tokens.json"), True))
    for mode_code, mode in ((1, "light"), (2, "dark")):
        captures = []
        for surface_code, surface in ((2, "native"), (3, "desktop")):
            shots = native_shots if surface_code == 2 else desktop_shots
            png = b"\x89PNG\r\n\x1a\n" + bytes([0, 0, 0, 13]) + b"IHDR" + (1).to_bytes(4, "big") + (1).to_bytes(4, "big")
            _write(os.path.join(shots, "product-%s-%s.png" % (surface, mode)), png)
            anchors = [{"role": role, "target": "#000000", "closestChannelDelta": 0, "matchingPixels": 1,
                        "requiredPixels": 1, "passed": True}
                       for role in ("background", "surface", "foreground", "primary", "focus", "danger")]
            captures.append({"surfaceCode": surface_code, "name": surface, "width": 1, "height": 1,
                             "bytes": len(png), "sha256": sha256_hex(png), "visiblePixels": 1,
                             "anchors": anchors, "passed": True})
        _write(path("artifacts/product-visual-%s.json" % mode),
               _serde_pretty({"schemaVersion": 1, "modeCode": mode_code, "tokenSha256": token_sha256,
                              "toleranceChannelDelta": 12, "captures": captures, "passed": True}))
    code, stdout, stderr = run_pam(["package"], cwd=directory)
    _ok(code, stdout, stderr, "pam package")
    release_bytes = _read(path("dist/product-release.json"), True)
    release = _json(release_bytes)
    eq(release.get("schemaVersionCode"), 1, "schemaVersionCode")
    eq(len(release["artifacts"]), 3, "artifacts")
    eq(len(release["visualEvidence"]), 2, "visualEvidence")
    eq(release["visualEvidence"][0].get("modeCode"), 1, "visualEvidence[0].modeCode")
    eq(release["visualEvidence"][1].get("modeCode"), 2, "visualEvidence[1].modeCode")
    eq(release["visualEvidence"][0]["captures"][0].get("surfaceCode"), 2, "captures[0].surfaceCode")
    eq(release["visualEvidence"][0]["captures"][1].get("surfaceCode"), 3, "captures[1].surfaceCode")
    eq(release["artifacts"][0].get("surfaceCode"), 3, "artifacts[0].surfaceCode")
    eq(release["artifacts"][0].get("path"), "apps/desktop/dist/product-desktop.zip", "artifacts[0].path")
    eq(release["artifacts"][1].get("surfaceCode"), 2, "artifacts[1].surfaceCode")
    eq(release["artifacts"][2].get("surfaceCode"), 1, "artifacts[2].surfaceCode")
    for item in release["artifacts"]:
        eq(len(item["sha256"]), 64, "artifact sha256 length")
        ensure(item["sizeBytes"] > 0, "artifact sizeBytes")
        ensure(not item["path"].endswith(".sha256"), "a sidecar was released: %s" % item["path"])
    eq(_read(path("dist/product-release.json.sha256")), "%s  product-release.json\n" % sha256_hex(release_bytes),
       "release sidecar")
    code, stdout, stderr = run_pam(["release:verify"], cwd=directory)
    _ok(code, stdout, stderr, "release:verify")
    ensure("Verified Product release" in text(stdout) and "(3 artifacts, 2 visual modes)" in text(stdout), text(stdout))
    native_dark = path("apps/native/artifacts/screenshots/product-native-dark.png")
    native_dark_bytes = _read(native_dark, True)
    _write(native_dark, b"tampered visual capture")
    code, _, stderr = run_pam(["release:verify"], cwd=directory)
    ensure(code != 0, "a tampered visual capture verified")
    ensure("visual capture digest mismatch" in text(stderr), text(stderr))
    _write(native_dark, native_dark_bytes)
    code, _, stderr = run_pam(["package"], cwd=directory)
    ensure(code != 0, "pam package overwrote the release")
    ensure("refusing to overwrite" in text(stderr), text(stderr))
    code, stdout, stderr = run_pam(["package", "--output", "dist-copy"], cwd=directory)
    _ok(code, stdout, stderr, "package --output dist-copy")
    eq(_read(path("dist-copy/product-release.json"), True) == release_bytes, True, "reproduced release")
    eq(_read(path("dist-copy/product-release.json.sha256"), True) == _read(path("dist/product-release.json.sha256"),
                                                                          True), True, "reproduced sidecar")
    code, stdout, stderr = run_pam(["release:verify", "dist-copy/product-release.json"], cwd=directory)
    _ok(code, stdout, stderr, "release:verify dist-copy")

    server_artifact = path("apps/server/dist/product-server.tar.gz")
    _write(server_artifact, b"tampered")
    code, _, stderr = run_pam(["release:verify"], cwd=directory)
    ensure(code != 0, "a tampered artifact verified")
    ensure("artifact size mismatch" in text(stderr), text(stderr))
    _write(server_artifact, b"server")
    _write(path("dist-copy/product-release.json.sha256"), "%s  product-release.json\n" % ("0" * 64))
    code, _, stderr = run_pam(["release:verify", "dist-copy/product-release.json"], cwd=directory)
    ensure(code != 0, "an invalid sidecar verified")
    ensure("manifest checksum mismatch" in text(stderr), text(stderr))

    linked = path("apps/server/dist/linked-release.tar.gz")
    os.symlink(server_artifact, linked)
    code, _, stderr = run_pam(["package", "--output", "dist-linked"], cwd=directory)
    ensure(code != 0, "a symlinked artifact was packaged")
    ensure("symbolic link" in text(stderr), text(stderr))
    os.remove(linked)
    unsafe = path("apps/server/dist/not portable.zip")
    _write(unsafe, b"unsafe")
    code, _, stderr = run_pam(["package", "--output", "dist-unsafe"], cwd=directory)
    ensure(code != 0, "a non-portable name was packaged")
    ensure("not portable" in text(stderr), text(stderr))
    os.remove(unsafe)
    os.remove(path("artifacts/product-visual-dark.json"))
    code, _, stderr = run_pam(["package", "--output", "dist-partial-visual"], cwd=directory)
    ensure(code != 0, "a single visual mode was packaged")
    ensure("requires both light and dark reports" in text(stderr), text(stderr))

    release_schema = _read_json(os.path.join(lib.REPO, "docs/schemas/product-release.schema.json"))
    eq(release_schema["properties"]["schemaVersionCode"].get("const"), 1, "release schema schemaVersionCode")
    eq(release_schema["properties"]["artifacts"].get("maxItems"), 64, "release schema artifacts.maxItems")
    eq(release_schema["properties"]["visualEvidence"].get("minItems"), 2, "release schema visualEvidence.minItems")

    _write(path("apps/desktop/target/debug/incremental/cache.bin"), bytes(64))
    code, stdout, stderr = run_pam(["clean", "--all"], cwd=directory)
    _ok(code, stdout, stderr, "clean --all")
    ensure(not os.path.exists(path("apps/desktop/target")), "apps/desktop/target survived clean --all")
    ensure(os.path.isfile(path("packages/contracts/src/ProductSnapshot.php")), "clean --all removed sources")


@test
def initializes_a_native_desktop_project(context):
    directory, stdout = _init(context, "init-desktop", ["--template", "desktop", "--no-install", "--no-interaction"])
    manifest = _read_json(os.path.join(directory, "composer.json"))
    eq(manifest["require"].get("pushinbr/pam-desktop"), "^2.1", "pushinbr/pam-desktop")
    eq(manifest["autoload"]["psr-4"].get("App\\"), "src/", "psr-4")
    eq(manifest["scripts"].get("start"), "pam-desktop run", "scripts.start")
    # The application skeleton is written by `pam desktop init` after the
    # install, so the 1.x web view files must be gone.
    ensure(not os.path.exists(os.path.join(directory, "app.php")), "app.php exists")
    ensure(not os.path.exists(os.path.join(directory, "resources/index.html")), "resources/index.html exists")
    ensure("pam composer install && pam desktop init && pam desktop dev" in text(stdout), text(stdout))
    invalid = _temp_dir(context, "init-desktop-socket")
    code, _, stderr = run_pam(["init", invalid, "--template", "desktop", "--socket", "--no-install"])
    ensure(code != 0, "--template desktop --socket was accepted")
    ensure("do not use --socket" in text(stderr), text(stderr))


@test
def benchmarks_an_http_endpoint(context):
    listener = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    listener.bind(("127.0.0.1", 0))
    listener.listen(16)
    listener.settimeout(30)
    context.defer(listener.close)
    port = listener.getsockname()[1]
    errors = []

    def serve():
        try:
            for _ in range(12):
                stream, _ = listener.accept()
                with stream:
                    stream.settimeout(30)
                    request = b""
                    while True:
                        chunk = stream.recv(256)
                        request += chunk
                        if not chunk or b"\r\n\r\n" in request:
                            break
                    stream.sendall(b"HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok")
        except BaseException as error:  # noqa: BLE001
            errors.append(error)

    thread = threading.Thread(target=serve, daemon=True)
    thread.start()
    code, stdout, stderr = run_pam(["benchmark", "http://127.0.0.1:%d/health" % port, "--requests", "12",
                                    "--concurrency", "3"])
    thread.join(35)
    if errors:
        raise errors[0]
    _ok(code, stdout, stderr, "pam benchmark")
    report = text(stdout)
    ensure("Successful" in report and "12" in report, report)
    ensure("Latency p95" in report, report)


def _seconds_to_stdout_eof(arguments):
    process = subprocess.Popen([lib.BIN] + arguments, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                               stderr=subprocess.PIPE, start_new_session=True)
    try:
        started = time.monotonic()
        data = process.stdout.read()
        elapsed = time.monotonic() - started
        process.wait(30)
    finally:
        if process.poll() is None:
            os.killpg(process.pid, signal.SIGKILL)
            process.wait()
    return elapsed, data, process.returncode, text(process.stderr.read())


@test
def closing_stdout_ends_the_pipe_like_php_cli(context):
    # Board #418: STDOUT was a dup() of fd 1 (php://stdout outside the CLI SAPI),
    # so fclose(STDOUT) left fd 1 open and the reader saw EOF only at exit.
    script = temporary_path("stdio-close.php")
    context.defer(lambda: remove(script))
    with open(script, "w") as handle:
        handle.write('<?php fwrite(STDOUT, "file"); fclose(STDOUT); sleep(3);')
    for arguments in (["-r", 'fwrite(STDOUT, "code"); fclose(STDOUT); sleep(3);'], [script]):
        elapsed, data, code, stderr = _seconds_to_stdout_eof(arguments)
        eq(code, 0, "%s exit (stderr=%s)" % (arguments[0], stderr))
        eq(data, b"file" if arguments == [script] else b"code", "%s stdout" % arguments[0])
        ensure(elapsed < 1.5, "%s: EOF %.2fs after the read, the script still sleeps 3 s" % (arguments[0], elapsed))


@test
def a_file_opened_after_closing_stdout_becomes_fd_1(context):
    # php-cli: fclose(STDOUT) frees fd 1, so the next file opened takes it and echo
    # writes there; the same for STDERR, fd 2 and error_log().
    target = temporary_path("stdio-close-target")
    context.defer(lambda: remove(target))
    context.defer(lambda: remove(target + ".2"))
    code, stdout, stderr = run_pam(["-r", (
        "fclose(STDOUT); fclose(STDERR); $out = fopen(getenv('TARGET'), 'w'); $err = fopen(getenv('TARGET') . '.2', 'w');"
        "echo 'echo'; error_log('two');"
    )], env={"TARGET": target})
    eq(code, 0, "exit")
    eq(stdout, b"", "stdout pipe after fclose(STDOUT)")
    eq(stderr, b"", "stderr pipe after fclose(STDERR)")
    with open(target, "rb") as handle:
        eq(handle.read(), b"echo", "fd 1 is the file opened after fclose(STDOUT)")
    with open(target + ".2", "rb") as handle:
        ensure(b"two" in handle.read(), "fd 2 is the file opened after fclose(STDERR)")


@test
def a_server_never_serves_with_a_closed_standard_descriptor(context):
    # A closed fd 1 must not become a listener or a connection: the boot's
    # fclose(STDOUT) leaves /dev/null there, and a handler's fclose(STDOUT)
    # closes only its copy, so the process output stays the log.
    for close_at_boot in (False, True):
        port = free_port()
        proc = Proc([lib.BIN, fixture("stdio_close_server.php")],
                    env={"PAM_TEST_PORT": str(port), "PAM_TEST_CLOSE_AT_BOOT": "1" if close_at_boot else "0"},
                    log_name="stdio-close-server")
        context.defer(proc.cleanup)
        log = os.path.realpath(proc.log_path)
        for target in ("/close", "/after"):
            response = _get_when_listening(port, target, proc)
            ensure(response is not None, "no answer on %s: %s" % (target, proc.log_tail()))
            eq(response.status, 200, "%s status (boot close=%s): %s" % (target, close_at_boot, proc.log_tail()))
            eq(response.json(), {"fd1": "/dev/null" if close_at_boot else log, "fd2": log},
               "fd 1 and 2 on %s (boot close=%s)" % (target, close_at_boot))
        proc.stop()


def _get_when_listening(port, target, proc):
    deadline = time.monotonic() + 15
    while not proc.exited() and time.monotonic() < deadline:
        try:
            return get(port, target, timeout=5.0)
        except OSError:
            time.sleep(0.05)
    return None


# A stand-in for vendor/bin/phpstan: records its arguments and, like PHPStan,
# stops when it has neither a config nor a path; a file named `broken.php`
# among the paths is an error.
_FAKE_PHPSTAN = r"""<?php
$arguments = array_slice($argv, 1);
file_put_contents(dirname(__DIR__, 2) . '/phpstan-arguments.json', json_encode($arguments));
$paths = array_values(array_filter($arguments, static fn ($a) => $a !== 'analyse' && !str_starts_with($a, '-')));
if ($paths === [] && !is_file('phpstan.neon') && !is_file('phpstan.neon.dist') && !is_file('phpstan.dist.neon')) {
    fwrite(STDERR, "At least one path must be specified to analyse.\n");
    exit(1);
}
foreach ($paths as $path) {
    if (is_file($path . '/broken.php')) {
        echo "Line 3: Function missing_function not found.\n";
        exit(1);
    }
}
echo "[OK] No errors\n";
"""


def _phpstan_project(context, name, files):
    root = _temp_dir(context, name)
    files = {"pam.json": json.dumps({"name": "x", "schema": 1, "type": 1, "version": "0.1.0"}),
             "vendor/bin/phpstan": _FAKE_PHPSTAN, **files}
    for entry, content in files.items():
        path = os.path.join(root, entry)
        os.makedirs(os.path.dirname(path), exist_ok=True)
        with open(path, "w") as handle:
            handle.write(content)
    return root


def _phpstan_lint(root):
    code, stdout, stderr = run_pam(["lint"], cwd=root)
    arguments = os.path.join(root, "phpstan-arguments.json")
    with open(arguments) as handle:
        return code, text(stdout), text(stderr), json.load(handle)


@test
def lint_gives_phpstan_the_template_paths_without_a_config(context):
    """PHPStan without a config and without a path stops with "At least one
    path must be specified to analyse", so a new app that installs it got a
    red `pam lint`. Without phpstan.neon, `pam lint` passes the PAM template
    paths that exist and says so; with a config, only the config decides."""
    template = {"app/Http/Controller.php": "<?php\n", "bootstrap/app.php": "<?php\n", "routes.php": "<?php\n",
                "tests/ExampleTest.php": "<?php\n"}
    options = ["analyse", "--no-progress", "--memory-limit=1G"]

    root = _phpstan_project(context, "lint-phpstan", template)
    code, stdout, stderr, arguments = _phpstan_lint(root)
    eq((code, arguments), (0, options + ["app", "bootstrap", "routes.php", "tests"]),
       "no config, no database/: %s %s" % (stdout, stderr))
    ensure("PHPStan has no phpstan.neon; analysing app, bootstrap, routes.php, tests." in stdout, stdout)

    # the native, native-ui and desktop templates keep the app in src/
    native = _phpstan_project(context, "lint-phpstan-native", {"src/Screens/Home.php": "<?php\n",
                                                               "tests/ExampleTest.php": "<?php\n"})
    code, stdout, stderr, arguments = _phpstan_lint(native)
    eq((code, arguments), (0, options + ["src", "tests"]), "native layout: %s %s" % (stdout, stderr))
    ensure("PHPStan has no phpstan.neon; analysing src, tests." in stdout, stdout)
    with open(os.path.join(native, "src/broken.php"), "w") as handle:
        handle.write("<?php\nmissing_function();\n")
    code, stdout, _, _ = _phpstan_lint(native)
    eq(code, 1, "error in src/: %s" % stdout)

    # an error PHPStan reports still fails the gate
    with open(os.path.join(root, "app/broken.php"), "w") as handle:
        handle.write("<?php\nmissing_function();\n")
    code, stdout, _, _ = _phpstan_lint(root)
    eq(code, 1, "error in app/: %s" % stdout)
    ensure("missing_function" in stdout, stdout)

    for config in ("phpstan.neon", "phpstan.neon.dist", "phpstan.dist.neon"):
        root = _phpstan_project(context, "lint-phpstan-config", {**template, config: "parameters:\n  paths: [app]\n"})
        code, stdout, stderr, arguments = _phpstan_lint(root)
        eq((code, arguments), (0, options), "%s: %s %s" % (config, stdout, stderr))
        ensure("phpstan.neon;" not in stdout, "%s: %s" % (config, stdout))

    # nothing of the template: PHPStan's own message, as before
    root = _phpstan_project(context, "lint-phpstan-empty", {})
    code, stdout, stderr, arguments = _phpstan_lint(root)
    eq((code, arguments), (1, options), "no template path: %s %s" % (stdout, stderr))
    ensure("At least one path must be specified" in stderr + stdout, stderr)
    ensure("Fix: create phpstan.neon with the `paths` to analyse." in stderr, stderr)
