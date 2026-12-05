#!/usr/bin/env python3
"""Black-box contract suite for the C `pam` binary.

Ports of the Rust integration tests deleted with the Rust core
(tests/{page_cache,server,cli,cluster,memory,dev}.rs on feat/rustless-cli).

    PAM_BIN=c/build/bin/pam python3 tests/contracts/run.py [--filter REGEX] [--list]

One line per test: PASS, FAIL, SKIP or GAP-C (the C core explicitly refuses a
feature the Rust test relied on; every assertion that does not depend on that
feature still ran and passed). Exits non-zero when any test FAILs.

The server fixtures require compat/composer-smoke/vendor; the runner installs
it with Composer (from the repo's composer.lock, offline cache first) into a
temporary workspace next to a copy of tests/fixtures, and removes it at exit.
Set PAM_CONTRACTS_KEEP=1 to keep the workspace and server logs.
"""

import argparse
import importlib
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
import traceback

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
sys.dont_write_bytecode = True

import lib  # noqa: E402

MODULES = ["page_cache", "server", "cli", "cli_manager", "cluster", "memory", "dev"]


def prepare_workspace():
    root = tempfile.mkdtemp(prefix="pam-contracts-")
    lib.WORKSPACE["root"] = root
    os.makedirs(os.path.join(root, "tests"))
    shutil.copytree(os.path.join(lib.REPO, "tests", "fixtures"), os.path.join(root, "tests", "fixtures"), symlinks=True)
    os.symlink(os.path.join(lib.REPO, "packages"), os.path.join(root, "packages"))
    smoke = os.path.join(root, "compat", "composer-smoke")
    os.makedirs(smoke)
    source = os.path.join(lib.REPO, "compat", "composer-smoke")
    for name in ("composer.json", "composer.lock"):
        shutil.copy(os.path.join(source, name), smoke)
    composer = shutil.which("composer")
    if composer is None:
        lib.WORKSPACE["vendor_error"] = "composer is not on PATH"
        return root
    try:
        done = subprocess.run(
            [composer, "install", "--no-interaction", "--no-progress", "--no-scripts", "--no-plugins", "--quiet"],
            cwd=smoke,
            stdin=subprocess.DEVNULL,
            stdout=subprocess.PIPE,
            stderr=subprocess.STDOUT,
            timeout=600,
        )
    except subprocess.TimeoutExpired:
        lib.WORKSPACE["vendor_error"] = "composer install timed out"
        return root
    if done.returncode == 0 and os.path.isfile(os.path.join(smoke, "vendor", "autoload.php")):
        lib.WORKSPACE["vendor"] = True
    else:
        lib.WORKSPACE["vendor_error"] = "composer install failed: " + done.stdout.decode("utf-8", "replace")[-500:]
    return root


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--filter", default=None, help="regex matched against module::test names")
    parser.add_argument("--list", action="store_true", help="list the tests and exit")
    arguments = parser.parse_args()

    for module in MODULES:
        importlib.import_module(module)
    pattern = re.compile(arguments.filter) if arguments.filter else None
    selected = [(m, n, f) for m, n, f in lib.TESTS if pattern is None or pattern.search("%s::%s" % (m, n))]
    if arguments.list:
        for module, name, _ in selected:
            print("%s::%s" % (module, name))
        return 0

    binary = lib.BIN
    if not binary or not os.access(binary, os.X_OK):
        print("PAM_BIN must point to an executable pam binary (got %r)" % binary, file=sys.stderr)
        return 2
    lib.BIN = os.path.abspath(binary)

    root = prepare_workspace()
    counts = {"PASS": 0, "FAIL": 0, "SKIP": 0, "GAP-C": 0}
    failures = []
    try:
        for module, name, function in selected:
            label = "%s::%s" % (module, name)
            context = lib.Context()
            started = time.monotonic()
            status, detail = "PASS", ""
            try:
                function(context)
            except lib.Skip as skip:
                status, detail = "SKIP", str(skip)
            except lib.Gap as gap:
                status, detail = "GAP-C", str(gap)
            except AssertionError as error:
                status, detail = "FAIL", str(error) or traceback.format_exc(limit=3)
            except Exception:  # noqa: BLE001
                status, detail = "FAIL", traceback.format_exc(limit=6)
            finally:
                for cleanup in reversed(context.cleanups):
                    try:
                        cleanup()
                    except Exception:  # noqa: BLE001
                        pass
            if status == "PASS" and context.gaps:
                status, detail = "GAP-C", "; ".join(context.gaps)
            elif status == "FAIL" and context.gaps:
                detail += " [also GAP-C: %s]" % "; ".join(context.gaps)
            counts[status] += 1
            elapsed = time.monotonic() - started
            line = "%-5s %s (%.1fs)" % (status, label, elapsed)
            if status != "PASS":
                line += ": " + detail.strip().replace("\n", "\n      ")
            print(line, flush=True)
            if status == "FAIL":
                failures.append(label)
    finally:
        if os.environ.get("PAM_CONTRACTS_KEEP") != "1":
            shutil.rmtree(root, ignore_errors=True)
        else:
            print("workspace kept at %s" % root)
    print(
        "\n%d passed, %d failed, %d skipped, %d C-core gaps (of %d)"
        % (counts["PASS"], counts["FAIL"], counts["SKIP"], counts["GAP-C"], len(selected))
    )
    for label in failures:
        print("  FAILED " + label)
    if counts["FAIL"]:
        return 1
    # CI runs with PAM_CONTRACTS_STRICT=1: a skipped contract is a failure.
    if os.environ.get("PAM_CONTRACTS_STRICT") == "1" and counts["SKIP"]:
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
