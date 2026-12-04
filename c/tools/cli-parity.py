#!/usr/bin/env python3
"""CLI parity harness: runs the same argv against the C `pam` and the Rust
reference `pam` 2.2.27 and compares stdout, stderr, exit code and the files
each run wrote.

The argument list is generated from the command catalog (c/cli/src/Catalog.php),
the PHP command classes (option literals), the embedded help texts (c/help) and
the `pam help <command>` output of both binaries: for every command it runs no
arguments, --help, -h, `help <command>`, every documented option (with a
missing and an invalid value when the option takes one), an unknown option and
extra positional arguments, both outside a project and inside a temporary
fixture project (which registers `desktop`, `mobile`, `sign` and other package
commands like a pam.json/Composer package would).

Every run gets its own directory, HOME/XDG/TMPDIR, stdin from /dev/null, a
fresh user+network+PID namespace (loopback only, every process it started is
killed when the case ends), PATH shims for tools that would touch the session
or the network (systemctl, ssh, git, ...), and a timeout. Run it through the
heavy queue:

    .norust/heavy python3 c/tools/cli-parity.py [--c BIN] [--rust BIN]
        [--jobs N] [--filter RE] [--out DIR] [--list]

The report (report.json + diffs.txt) goes to --out (default: a new directory
under $TMPDIR). Exit status: 0 when every case matches, 1 otherwise.
"""

import argparse
import concurrent.futures
import hashlib
import json
import os
import re
import shutil
import signal
import subprocess
import sys
import tempfile
import time

HERE = os.path.dirname(os.path.abspath(__file__))
C_ROOT = os.path.dirname(HERE)
REPO = os.path.dirname(C_ROOT)

# Commands that serve, watch or stream: only exercised with short timeouts.
LONG_RUNNING = {"start", "serve", "dev", "up", "top", "logs", "daemon", "dashboard:start",
                "traffic:start", "monit", "run", "octane:start", "__pamd", "__manager_local",
                "__manager_dashboard_server"}
# Names outside Catalog::COMMANDS that the CLI routes.
EXTRA_COMMANDS = ["heap", "fibers", "connections", "trace", "production", "desktop", "mobile", "sign",
                  "octane:start", "octane:stop", "octane:status", "octane:reload", "serve", "exec",
                  "artisan", "console", "devices", "devtools", "make:controller", "make:model",
                  "make:migration", "make:test", "make:view", "make:command", "make:component",
                  "make:screen", "make:request", "make:resource", "make:native-view"]
GLOBAL_CASES = [
    [], ["--help"], ["-h"], ["help"], ["--version"], ["-V"], ["-v"], ["version"], ["help", "nosuch"],
    ["help", "help"], ["help", "--help"], ["help", "start", "extra"], ["nosuch"], ["nosuch.php"],
    ["--nosuch"], ["-r"], ["-r", "echo 1+1;"], ["-r", "echo $argv[1] ?? 'none';", "a"], ["-r", "syntax error("],
    ["-r", "exit(3);"], ["--json-errors"], ["--json-errors", "nosuch.php"], ["--json-errors", "ps", "--bogus"],
    ["--json-errors", "--version"], ["hello.php"], ["hello.php", "a", "b"], ["exec", "hello.php", "x"],
    ["./hello.php"], ["fail.php"], ["."], ["--", "hello.php"], ["help", "make:controller"],
    ["help", "desktop"], ["help", "mobile"], ["help", "sign"], ["help", "octane:start"],
    # php-cli compatible engine flags, parsed before any command or project lookup
    ["-n"], ["-n", "hello.php"], ["-n", "-r", "echo PHP_VERSION_ID > 0 ? 'y' : 'n';"], ["-d"],
    ["-d", "memory_limit=64M", "-r", "echo ini_get('memory_limit');"], ["-dmemory_limit=96M", "-r",
    "echo ini_get('memory_limit');"], ["--define", "precision=3", "-r", "echo 1/3;"], ["-d", "bogus"],
    ["-c"], ["-c", "/nonexistent.ini", "hello.php"], ["-c/nonexistent.ini", "-r", "echo 1;"], ["-f"],
    ["-f", "hello.php", "x"], ["-f", "nosuch.php"], ["-"], ["-", "--", "a"], ["-n", "ps"], ["-r", "echo 1;", "--json"],
]
# Package-command dispatch (pam.json / installed Composer packages) and project-kind forwarding.
CONTEXT_CASES = {
    "proj": [["hello"], ["hello", "a", "b"], ["make:widget", "X"], ["desktop", "dev", "."], ["mobile", "run", "--fail"],
             ["sign", "--fail"], ["sign", "--check"], ["production", "certify"], ["commands"], ["commands", "--json"]],
    "desktop": [["dev"], ["dev", "--watch"], ["desktop", "build"], ["desktop", "--fail"], ["commands"], ["mobile"],
                ["sign"], ["build"], ["package"], ["release", "--check"]],
    "native": [["serve"], ["start"], ["start", "--workers", "2"], ["dev"], ["mobile", "doctor"], ["mobile", "--fail"],
               ["sign"], ["sign", "--fail"], ["production", "certify", "--x"], ["production", "bogus"],
               ["make:screen", "Home"], ["make:controller", "Home"], ["build"], ["commands", "--json"], ["desktop"]],
    "broken": [["hello.php"], ["exec", "hello.php"], ["-r", "echo 1;"], ["start"], ["start", "--help"], ["serve"],
               ["dev"], ["info"], ["commands"], ["doctor"], ["ps"], ["cache:purge"], ["nosuch"], ["mobile"], ["completion", "bash"],
               ["catalog", "--json"], ["--version"], ["help", "start"], ["build"], ["make:controller", "Home"]],
    "laravel": [["artisan", "list"], ["artisan"], ["serve"], ["commands"], ["make:controller", "Home"]],
}
SHIMS = ["systemctl", "launchctl", "loginctl", "ssh", "scp", "rsync", "git", "sudo", "xdg-open",
         "open", "notify-send", "gdbus", "dbus-send", "gsettings", "adb", "emulator", "docker",
         "curl", "wget", "code", "codium", "nvim", "vim", "crontab"]
SCRIPTS = {
    "hello.php": "<?php\necho 'hello ', implode(',', array_slice($argv, 1)), \"\\n\";\n",
    "fail.php": "<?php\nfwrite(STDERR, \"boom\\n\");\nexit(4);\n",
}


def _bin(name, status=0):
    return ("#!/bin/sh\necho \"%s:$*\"\necho \"pkg=$PAM_PACKAGE_COMMAND native=${PAM_NATIVE_HOME:+set}\" >&2\n"
            "[ \"$1\" = --fail ] && exit 2\nexit %d\n" % (name, status))


def _installed(package, commands):
    """vendor/composer/installed.json declaring package commands (extra.pam.commands), as Composer writes it."""
    return json.dumps({"packages": [{"name": package, "version": "1.0.0", "type": "library",
                                     "install-path": "../" + package,
                                     "extra": {"pam": {"commands": commands}}}], "dev": True}, indent=2) + "\n"


COMPOSER_JSON = json.dumps({"name": "parity/fixture", "require": {"php": ">=8.3"},
                            "autoload": {"psr-4": {"App\\": "app/"}}}, indent=2) + "\n"
# Project contexts besides "out" (an empty directory): an API project whose pam.json registers
# commands (desktop/mobile/sign included), a PAM Desktop project and a PAM Native project whose
# commands come from an installed Composer package, and a Laravel project.
FIXTURES = {
    "proj": {
        "pam.json": json.dumps({
            "$schema": "https://push-in.github.io/pam-docs/schemas/pam.schema.json",
            "name": "parity-fixture", "schema": 1, "type": 1, "version": "0.1.0",
            "commands": {
                "desktop": {"bin": "bin/desktop", "description": "PAM Desktop"},
                "mobile": {"bin": "bin/mobile", "description": "PAM Native"},
                "sign": {"bin": "bin/sign", "description": "Release signing"},
                "hello": {"script": "hello.php", "description": "Say hello", "arguments": ["fixed"]},
                "make:widget": "hello.php",
            },
        }, indent=2) + "\n",
        "composer.json": COMPOSER_JSON,
        "app/.gitkeep": "",
        "bin/desktop": _bin("desktop"),
        "bin/mobile": _bin("mobile", 3),
        "bin/sign": _bin("sign"),
    },
    "desktop": {
        "pam.json": json.dumps({"name": "parity-desktop", "schema": 1, "type": 4, "version": "0.1.0"},
                               indent=2) + "\n",
        "composer.json": COMPOSER_JSON,
        "vendor/composer/installed.json": _installed("pushinbr/pam-desktop", {
            "desktop": {"bin": "bin/pam-desktop", "description": "PAM Desktop"}}),
        "vendor/pushinbr/pam-desktop/bin/pam-desktop": _bin("pam-desktop"),
    },
    "native": {
        "pam-native.json": json.dumps({"name": "parity-native"}) + "\n",
        "composer.json": COMPOSER_JSON,
        "vendor/composer/installed.json": _installed("pushinbr/pam-native", {
            "mobile": {"bin": "bin/pam-native", "description": "PAM Native"},
            "sign": {"bin": "bin/pam-native-sign", "description": "Release signing"},
            "dev": {"bin": "bin/pam-native-dev", "description": "Native dev session"},
            "production:certify": {"bin": "bin/pam-native-certify"},
            "make:screen": {"bin": "bin/pam-native-make"}}),
        "vendor/pushinbr/pam-native/bin/pam-native": _bin("pam-native"),
        "vendor/pushinbr/pam-native/bin/pam-native-sign": _bin("pam-native-sign"),
        "vendor/pushinbr/pam-native/bin/pam-native-dev": _bin("pam-native-dev"),
        "vendor/pushinbr/pam-native/bin/pam-native-certify": _bin("pam-native-certify", 5),
        "vendor/pushinbr/pam-native/bin/pam-native-make": _bin("pam-native-make"),
    },
    "broken": {
        "pam.json": json.dumps({"name": "parity-broken", "schema": 1, "type": 1, "commands": ["bad"]}) + "\n",
        "composer.json": COMPOSER_JSON,
    },
    "laravel": {
        "artisan": "<?php\necho 'artisan ', implode(' ', array_slice($argv, 1)), \"\\n\";\n",
        "composer.json": COMPOSER_JSON,
    },
}
# Text differences kept on purpose: (pattern, mask, reason). Masked on both sides; a case that only
# differs inside these masks is reported as "a:kept".
KEPT_TEXT = [
    (re.compile(r"(Optional CLI comparison: Embed [^ \\\n]+ / CLI )[^\\\n\"]+|"
                r"(Embed-only extensions: )[^\\\n\"]+|"
                r"(\"diagnosticsSha256\": )\"[0-9a-f]+\"|[●▲] \[(ok|warn)\](?= Optional CLI comparison: Embed \S+ /)"),
     "<CLI-COMPARISON>",
     "doctor compares the embed runtime with the host PHP CLI; the Rust install found its own bin/php "
     "launcher (itself) first on PATH, the C core skips its own binary"),
    (re.compile(r"(Embed php\.ini: )[^\\\n\"]+|(Embed scanned INI files: )\d+"), "<INI-LAYOUT>",
     "install layout: a dev static build compiles its extensions in and reads the SDK php.ini (no conf.d)"),
]
# Behavior differences kept on purpose: (context regex, argv regex, reason) -> verdict "b:kept".
KEPT_BEHAVIOR = [
    (re.compile(r"^broken$"), re.compile(r'^\["(-r|exec|hello\.php)"'),
     "running a PHP script (`pam file.php`, `exec`, `-r`) does not validate the project's pam.json command "
     "registrations (Rust failed with them): no project discovery or JSON parse on the script start path"),
]
# Implementation caches, not user-visible output: the C core keeps an opcache file cache.
IGNORED_HOME = re.compile(r"^\.cache(/pam(/opcache-[^/]+(/.*)?)?)?$")
# Composer (the same phar on both sides) creates its own cache directories lazily.
COMPOSER_CACHE = re.compile(r"^\.cache/composer/")
OPTION_RE = re.compile(r"(?<![\w-])(--[a-z][a-z0-9-]*)(?:[ =]([A-Z][A-Z0-9_|:.-]*|<[^>]+>|\[[^\]]+\]))?")


def php_command_classes():
    """name -> PHP source of the command class that handles it."""
    sources = {}
    for root, _dirs, files in os.walk(os.path.join(C_ROOT, "cli", "src")):
        for name in files:
            if not name.endswith(".php"):
                continue
            path = os.path.join(root, name)
            with open(path, encoding="utf-8") as handle:
                text = handle.read()
            match = re.search(r"function names\(\)[^{]*\{\s*return \[([^\]]*)\]", text)
            if match:
                for command in re.findall(r"'([^']+)'", match.group(1)):
                    sources[command] = text
                const = re.search(r"const NAME = '([^']+)'", text)
                if "static::NAME" in match.group(1) and const:
                    sources[const.group(1)] = text
    return sources


def catalog_commands():
    with open(os.path.join(C_ROOT, "cli", "src", "Catalog.php"), encoding="utf-8") as handle:
        text = handle.read()
    block = text[text.index("const COMMANDS"):text.index("const JSON_COMMANDS")]
    return re.findall(r"^\s*'([^']+)' => \[", block, re.M)


def help_output(binary, command):
    env = {"PATH": "/usr/bin:/bin", "HOME": tempfile.gettempdir(), "NO_COLOR": "1", "TERM": "dumb",
           "LANG": "C.UTF-8"}
    try:
        out = subprocess.run([binary, "help", command], capture_output=True, timeout=10, env=env,
                             stdin=subprocess.DEVNULL, cwd=tempfile.gettempdir())
        return out.stdout.decode("utf-8", "replace") + out.stderr.decode("utf-8", "replace")
    except (OSError, subprocess.TimeoutExpired):
        return ""


def options_for(command, php_sources, c_bin, rust_bin):
    """{option: takes_value} for a command."""
    texts = [help_output(c_bin, command), help_output(rust_bin, command)]
    help_file = os.path.join(C_ROOT, "help", command.replace(":", "__") + ".txt")
    if os.path.isfile(help_file):
        with open(help_file, encoding="utf-8") as handle:
            texts.append(handle.read())
    options = {}
    for text in texts:
        for option, value in OPTION_RE.findall(text):
            if option in ("--help", "--version"):
                continue
            options[option] = options.get(option, False) or bool(value)
    source = php_sources.get(command, "")
    for option in re.findall(r"'(--[a-z][a-z0-9-]*)'", source):
        if option not in ("--help", "--version"):
            options.setdefault(option, False)
    return dict(sorted(options.items()))


def generate(c_bin, rust_bin):
    php_sources = php_command_classes()
    commands = []
    for name in catalog_commands() + EXTRA_COMMANDS:
        if name not in commands:
            commands.append(name)
    cases = []
    for argv in GLOBAL_CASES:
        for context in ("out", "proj", "desktop", "native", "laravel") if len(argv) <= 2 else ("out", "proj"):
            cases.append({"argv": argv, "context": context})
    for context, argvs in CONTEXT_CASES.items():
        for argv in argvs:
            cases.append({"argv": argv, "context": context})
    for command in commands:
        options = options_for(command, php_sources, c_bin, rust_bin)
        per_context = [[command], [command, "--help"], [command, "-h"], ["help", command],
                       [command, "--bogus-option"], [command, "extra-a", "extra-b", "extra-c"]]
        if command not in options and "--json" not in options:
            per_context.append([command, "--json"])
        for argv in per_context:
            for context in ("out", "proj"):
                cases.append({"argv": argv, "context": context})
        cases.append({"argv": ["--json-errors", command, "--bogus-option"], "context": "out"})
        for context in ("desktop", "native", "laravel"):
            for argv in ([command], [command, "--help"], [command, "extra-a"]):
                cases.append({"argv": argv, "context": context})
        for option, takes_value in options.items():
            cases.append({"argv": [command, option], "context": "proj"})
            if takes_value:
                cases.append({"argv": [command, option, "@@invalid@@"], "context": "proj"})
            else:
                cases.append({"argv": [command, option], "context": "out"})
    seen = set()
    unique = []
    for index, case in enumerate(cases):
        key = (case["context"], tuple(case["argv"]))
        if key in seen:
            continue
        seen.add(key)
        case["long"] = bool(case["argv"]) and case["argv"][0] in LONG_RUNNING
        unique.append(case)
    for index, case in enumerate(unique):
        case["id"] = "%04d" % index
    return unique


def write_fixture(directory, context):
    files = dict(SCRIPTS)
    files.update(FIXTURES.get(context, {}))
    os.makedirs(directory, exist_ok=True)
    for relative, content in files.items():
        path = os.path.join(directory, relative)
        os.makedirs(os.path.dirname(path), exist_ok=True)
        with open(path, "w", encoding="utf-8") as handle:
            handle.write(content)
        if "bin/" in relative:
            os.chmod(path, 0o755)


def write_shims(directory):
    os.makedirs(directory, exist_ok=True)
    for name in SHIMS:
        path = os.path.join(directory, name)
        with open(path, "w", encoding="utf-8") as handle:
            handle.write("#!/bin/sh\necho \"shim: %s $*\" >&2\nexit 97\n" % name)
        os.chmod(path, 0o755)


def snapshot(root):
    """relative path -> (kind, sha256 of normalized content) for every entry under root."""
    entries = {}
    for current, dirs, files in os.walk(root):
        dirs.sort()
        for name in dirs + files:
            path = os.path.join(current, name)
            relative = os.path.relpath(path, root)
            if os.path.islink(path):
                entries[relative] = ("link", "")
            elif os.path.isdir(path):
                entries[relative] = ("dir", "")
            else:
                try:
                    with open(path, "rb") as handle:
                        data = handle.read(1 << 20)
                except OSError:
                    data = b""
                entries[relative] = ("file", hashlib.sha256(data).hexdigest()[:16])
    return entries


class Runner:
    def __init__(self, args):
        self.args = args
        self.root = args.work
        self.c_bin = os.path.abspath(args.c)
        self.rust_bin = os.path.abspath(args.rust)
        self.shims = os.path.join(self.root, "shims")
        write_shims(self.shims)
        self.fixtures = {}
        for context in ["out"] + list(FIXTURES):
            self.fixtures[context] = os.path.join(self.root, "fixture-" + context)
            write_fixture(self.fixtures[context], context)
        self.binaries = []
        for binary in (self.c_bin, self.rust_bin):
            real = os.path.realpath(binary)
            # the Rust launcher (bin/pam-run) execs its sibling bin/pam
            self.binaries += [binary, real, os.path.join(os.path.dirname(real), "pam")]
        self.bin_dirs = {side: os.path.dirname(os.path.realpath(binary))
                         for side, binary in (("c", self.c_bin), ("rust", self.rust_bin))}
        # The release layout ships the PAM Native SDK as share/pam/native (editor assets, package
        # commands); a dev build does not, so both sides get the reference install's copy.
        self.native_home = args.native_home
        if self.native_home is None:
            for binary in (self.c_bin, self.rust_bin):
                candidate = os.path.join(os.path.dirname(os.path.dirname(os.path.realpath(binary))), "share/pam/native")
                if os.path.isdir(candidate):
                    self.native_home = candidate
                    break
        self.install_roots = sorted({os.path.dirname(os.path.dirname(path)) for path in self.binaries},
                                    key=len, reverse=True)

    def normalize(self, text, base):
        text = text.replace(base, "<D>")
        for binary in sorted(set(self.binaries), key=len, reverse=True):
            text = text.replace(binary, "<PAM>")
        for root in self.install_roots:
            text = text.replace(root, "<PAMROOT>")
        text = text.replace(self.root, "<ROOT>")
        text = re.sub(r"(?<![\w.])v?(3\.0\.0-dev|2\.2\.27)(?![\w.])", "<VER>", text)
        text = re.sub(r"powered by (C|Rust) \+ Embed SAPI\s*", "powered by <IMPL> + Embed SAPI ", text)
        text = re.sub(r" +<VER>│", " <VER>│", text)
        text = re.sub(r" +│", " │", text)
        text = re.sub(r"\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?(Z|[+-]\d\d:?\d\d)?", "<TS>", text)
        text = re.sub(r"\b\d+(\.\d+)?\s?(ns|µs|us|ms|s)\b", "<DUR>", text)
        text = re.sub(r"\bpid[ =:]\s*\d+", "pid <PID>", text, flags=re.I)
        text = re.sub(r'"generatedAtUnixMs": \d+', '"generatedAtUnixMs": <MS>', text)
        return text

    @staticmethod
    def mask_kept(c_text, rust_text):
        """Masks the differences kept on purpose (KEPT_TEXT) on both sides; returns (c, rust, reasons that differed)."""
        hits = []
        for pattern, replacement, reason in KEPT_TEXT:
            if [m.group(0) for m in pattern.finditer(c_text)] != [m.group(0) for m in pattern.finditer(rust_text)]:
                hits.append(reason)
            c_text = pattern.sub(replacement, c_text)
            rust_text = pattern.sub(replacement, rust_text)
        return c_text, rust_text, hits

    def run_side(self, case, side):
        base = os.path.join(self.root, "cases", case["id"], side)
        work = os.path.join(base, "work")
        home = os.path.join(base, "home")
        tmp = os.path.join(base, "tmp")
        for directory in (home, tmp):
            os.makedirs(directory)
        shutil.copytree(self.fixtures[case["context"]], work, symlinks=True)
        before_work = snapshot(work)
        binary = self.c_bin if side == "c" else self.rust_bin
        env = {
            # like the release launcher: the install's bin (pam, php) first
            "PATH": self.shims + ":" + self.bin_dirs[side] + ":/usr/local/bin:/usr/bin:/bin",
            "HOME": home, "TMPDIR": tmp, "XDG_CONFIG_HOME": os.path.join(home, ".config"),
            "XDG_DATA_HOME": os.path.join(home, ".local/share"), "XDG_CACHE_HOME": os.path.join(home, ".cache"),
            "XDG_STATE_HOME": os.path.join(home, ".local/state"), "XDG_RUNTIME_DIR": os.path.join(tmp, "run"),
            "NO_COLOR": "1", "PAM_COLOR": "never", "TERM": "dumb", "LANG": "C.UTF-8", "LC_ALL": "C.UTF-8",
            "COLUMNS": "100", "USER": "parity", "LOGNAME": "parity", "SHELL": "/bin/sh",
        }
        if self.native_home:
            env["PAM_NATIVE_HOME"] = self.native_home
        os.makedirs(env["XDG_RUNTIME_DIR"], mode=0o700)
        timeout = self.args.long_timeout if case["long"] else self.args.timeout
        uid, gid = os.getuid(), os.getgid()
        # Outer namespace: root, brings loopback up; inner one maps back to our uid.
        command = ["unshare", "-r", "-n", "-p", "-f", "--mount-proc", "--kill-child", "sh", "-c",
                   'ip link set lo up 2>/dev/null; exec unshare --user --map-user=%d --map-group=%d "$@"' % (uid, gid),
                   "sh", binary] + case["argv"]
        started = time.monotonic()
        process = subprocess.Popen(command, cwd=work, env=env, stdin=subprocess.DEVNULL,
                                   stdout=subprocess.PIPE, stderr=subprocess.PIPE, start_new_session=True)
        timed_out = False
        try:
            stdout, stderr = process.communicate(timeout=timeout)
        except subprocess.TimeoutExpired:
            timed_out = True
            os.killpg(process.pid, signal.SIGKILL)  # the session this harness created for the case
            stdout, stderr = process.communicate()
        elapsed = time.monotonic() - started
        after_work = snapshot(work)
        files = {}
        for relative, entry in after_work.items():
            if before_work.get(relative) != entry:
                files["work/" + relative] = entry[0] if entry[0] != "file" else "file"
        for relative in before_work:
            if relative not in after_work:
                files["work/" + relative] = "deleted"
        for relative, entry in snapshot(home).items():
            if not IGNORED_HOME.match(relative) and not COMPOSER_CACHE.match(relative):
                files["home/" + relative] = entry[0]
        for relative, entry in snapshot(tmp).items():
            if relative != "run":
                files["tmp/" + relative] = entry[0]
        result = {
            "code": "timeout" if timed_out else process.returncode,
            "stdout": self.normalize(stdout.decode("utf-8", "replace"), base),
            "stderr": self.normalize(stderr.decode("utf-8", "replace"), base),
            "files": {self.normalize(k, base): v for k, v in sorted(files.items())},
            "seconds": round(elapsed, 3),
        }
        if not self.args.keep:
            shutil.rmtree(base, ignore_errors=True)
        return result

    def run_case(self, case):
        c = self.run_side(case, "c")
        rust = self.run_side(case, "rust")
        verdict = classify(c, rust)
        if verdict != "same":
            for context, argv, reason in KEPT_BEHAVIOR:
                if context.search(case["context"]) and argv.search(json.dumps(case["argv"])):
                    verdict = "b:kept"
                    c["kept"] = [reason]
        if verdict == "a:text":
            c_out, rust_out, hits_out = self.mask_kept(c["stdout"], rust["stdout"])
            c_err, rust_err, hits_err = self.mask_kept(c["stderr"], rust["stderr"])
            if c_out == rust_out and c_err == rust_err:
                verdict = "a:kept"
                c["kept"] = sorted(set(hits_out + hits_err))
        return {**case, "verdict": verdict, "c": c, "rust": rust}


MISSING_MARKERS = ("not available in the C core", "unknown command", "is not a file", "Could not open input file",
                   "cannot open")


def classify(c, rust):
    if c["code"] == rust["code"] and c["stdout"] == rust["stdout"] and c["stderr"] == rust["stderr"] \
            and c["files"] == rust["files"]:
        return "same"
    c_text = c["stdout"] + c["stderr"]
    rust_text = rust["stdout"] + rust["stderr"]
    if any(m in c_text and m not in rust_text for m in MISSING_MARKERS) or c["files"] != rust["files"]:
        return "c:behavior"
    if (c["code"] == "timeout") != (rust["code"] == "timeout"):
        return "c:behavior"
    if c["code"] != rust["code"]:
        return "b:exit"
    return "a:text"


def render_diff(result):
    import difflib
    lines = ["=== [%s] %s %s  (%s)" % (result["id"], result["context"], json.dumps(result["argv"]), result["verdict"])]
    c, rust = result["c"], result["rust"]
    if c["code"] != rust["code"]:
        lines.append("  exit: c=%s rust=%s" % (c["code"], rust["code"]))
    for stream in ("stdout", "stderr"):
        if c[stream] != rust[stream]:
            diff = difflib.unified_diff(rust[stream].splitlines(), c[stream].splitlines(), "rust/" + stream,
                                        "c/" + stream, n=1, lineterm="")
            lines.extend("  " + line for line in list(diff)[:40])
    if c["files"] != rust["files"]:
        only_c = sorted(set(c["files"].items()) - set(rust["files"].items()))
        only_rust = sorted(set(rust["files"].items()) - set(c["files"].items()))
        lines.append("  files only c: %s" % only_c[:15])
        lines.append("  files only rust: %s" % only_rust[:15])
    return "\n".join(lines)


def main():
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("--c", default=os.path.join(C_ROOT, "build", "pam-run"))
    parser.add_argument("--rust", default=os.path.expanduser("~/.local/bin/pam"))
    parser.add_argument("--jobs", type=int, default=4)
    parser.add_argument("--timeout", type=float, default=20)
    parser.add_argument("--long-timeout", type=float, default=4)
    parser.add_argument("--filter", default=None, help="regex over 'context argv...'")
    parser.add_argument("--out", default=None)
    parser.add_argument("--list", action="store_true", help="print the generated cases and exit")
    parser.add_argument("--native-home", default=None, help="PAM_NATIVE_HOME for both sides (default: the "
                        "first install that ships share/pam/native)")
    parser.add_argument("--work-root", default="/tmp", help="parent of the short per-run work directory")
    parser.add_argument("--keep", action="store_true", help="keep each case's directories")
    args = parser.parse_args()
    for binary in (args.c, args.rust):
        if not os.access(binary, os.X_OK):
            sys.exit("not executable: %s" % binary)
    cases = generate(args.c, args.rust)
    if args.filter:
        pattern = re.compile(args.filter)
        cases = [case for case in cases if pattern.search(case["context"] + " " + " ".join(case["argv"]))]
    if args.list:
        for case in cases:
            print(case["id"], case["context"], json.dumps(case["argv"]))
        print("%d cases" % len(cases), file=sys.stderr)
        return 0
    out = args.out or tempfile.mkdtemp(prefix="pam-cli-parity.")
    os.makedirs(out, exist_ok=True)
    # Short root: the daemon's unix socket lives under XDG_RUNTIME_DIR (SUN_LEN is 108 bytes).
    args.work = tempfile.mkdtemp(prefix="pcp.", dir=args.work_root)
    runner = Runner(args)
    results = []
    started = time.monotonic()
    try:
        with concurrent.futures.ThreadPoolExecutor(max_workers=args.jobs) as pool:
            for result in pool.map(runner.run_case, cases):
                results.append(result)
                if len(results) % 100 == 0:
                    print("[parity] %d/%d" % (len(results), len(cases)), file=sys.stderr)
    finally:
        if not args.keep:
            shutil.rmtree(args.work, ignore_errors=True)
    counts = {}
    for result in results:
        counts[result["verdict"]] = counts.get(result["verdict"], 0) + 1
    with open(os.path.join(out, "report.json"), "w", encoding="utf-8") as handle:
        json.dump({"total": len(results), "counts": counts, "results": results}, handle, indent=1)
    with open(os.path.join(out, "diffs.txt"), "w", encoding="utf-8") as handle:
        for result in results:
            if result["verdict"] not in ("same", "a:kept", "b:kept"):
                handle.write(render_diff(result) + "\n")
    print("total=%d %s (%.0fs) report=%s" % (len(results), " ".join("%s=%d" % kv for kv in sorted(counts.items())),
                                             time.monotonic() - started, out))
    kept = {}
    for result in results:
        for reason in result["c"].get("kept", []):
            kept[reason] = kept.get(reason, 0) + 1
    for reason, count in sorted(kept.items()):
        print("  kept x%d: %s" % (count, reason))
    clean = sum(counts.get(verdict, 0) for verdict in ("same", "a:kept", "b:kept"))
    return 0 if clean == len(results) else 1


if __name__ == "__main__":
    sys.exit(main())
