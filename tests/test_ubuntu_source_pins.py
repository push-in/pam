"""scripts/check-ubuntu-source-pins.py: the release build's Ubuntu source pins.

The fixtures model the apt indexes of the release container (ubuntu:22.04):
jammy and jammy-updates as binary Packages indexes, jammy-security as a
Sources index, and a fixture repository root with the pins of the two build
scripts.
"""

from __future__ import annotations

import importlib.util
import os
import re
import subprocess
import sys
import tempfile
import unittest
import unittest.mock
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SCRIPT = ROOT / "scripts/check-ubuntu-source-pins.py"
FIXTURES = ROOT / "tests/fixtures/ubuntu-source-pins"
CURRENT = (
    f"jammy={FIXTURES / 'jammy.Packages'}",
    f"jammy-updates={FIXTURES / 'jammy-updates.Packages'}",
    f"jammy-security={FIXTURES / 'jammy-security.Sources'}",
)
NEWER_CURL = (*CURRENT[:2], f"jammy-security={FIXTURES / 'jammy-security-newer.Sources'}")

# `*_UBUNTU=` pins the check leaves out, with the reason. libgd's source
# package comes from a newer Ubuntu series than the container's (jammy has no
# libgd 2.3.3), so jammy's indexes cannot tell whether it is current.
NOT_FROM_JAMMY = {"GD_UBUNTU"}


def load_script():
    spec = importlib.util.spec_from_file_location("check_ubuntu_source_pins", SCRIPT)
    module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = module
    spec.loader.exec_module(module)
    return module


def run(*arguments: str, root: Path = FIXTURES / "root", github: bool = False) -> subprocess.CompletedProcess:
    environment = {key: value for key, value in os.environ.items() if key != "GITHUB_ACTIONS"}
    if github:
        environment["GITHUB_ACTIONS"] = "true"
    return subprocess.run(
        [sys.executable, str(SCRIPT), "--root", str(root), *arguments],
        capture_output=True,
        text=True,
        timeout=60,
        check=False,
        env=environment,
    )


def indexes(*specs: str) -> list[str]:
    return [argument for spec in specs for argument in ("--index", spec)]


class UbuntuSourcePinsTest(unittest.TestCase):
    def test_pins_equal_to_the_newest_published_revision_pass(self) -> None:
        result = run(*indexes(*CURRENT))

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn(
            "curl 7.81.0-1ubuntu1.30 (CURL_UBUNTU, c/tools/build-curl-ldap.sh): current "
            "(jammy-updates, jammy-security)",
            result.stdout,
        )
        self.assertIn(
            "libxslt 1.1.34-4ubuntu0.22.04.5 (XSLT_UBUNTU, c/tools/build-static-php.sh): current "
            "(jammy-updates, jammy-security)",
            result.stdout,
        )

    def test_a_newer_security_revision_fails_and_names_the_variables_to_raise(self) -> None:
        result = run(*indexes(*NEWER_CURL))

        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertIn(
            "curl 7.81.0-1ubuntu1.30 (CURL_UBUNTU, c/tools/build-curl-ldap.sh) is behind 7.81.0-1ubuntu1.31 "
            "(jammy-security): set CURL_UBUNTU=1ubuntu1.31 in c/tools/build-curl-ldap.sh and "
            "CURL_DEBIAN_SHA256 to the SHA-256 of curl_7.81.0-1ubuntu1.31.debian.tar.xz "
            "(listed in that pocket's Sources index)",
            result.stdout,
        )
        self.assertIn("libxslt 1.1.34-4ubuntu0.22.04.5 (XSLT_UBUNTU, c/tools/build-static-php.sh): current", result.stdout)
        self.assertNotIn("::", result.stdout)

    def test_in_github_actions_a_release_gets_an_error_on_the_pin_line(self) -> None:
        result = run(*indexes(*NEWER_CURL), github=True)

        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertRegex(
            result.stdout,
            r"(?m)^::error file=c/tools/build-curl-ldap\.sh,line=4,title=Ubuntu source pin::curl 7\.81\.0-1ubuntu1\.30 .* is behind",
        )
        self.assertNotIn("file=c/tools/build-static-php.sh", result.stdout)

    def test_warn_only_reports_a_pin_behind_as_a_warning_and_passes(self) -> None:
        result = run("--warn-only", *indexes(*NEWER_CURL), github=True)

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("is behind 7.81.0-1ubuntu1.31 (jammy-security): set CURL_UBUNTU=1ubuntu1.31", result.stdout)
        self.assertRegex(result.stdout, r"(?m)^::warning file=c/tools/build-curl-ldap\.sh,line=4,")
        self.assertNotIn("::error", result.stdout)

    def test_a_pin_the_archive_does_not_publish_fails(self) -> None:
        root = self.fixture_root(curl_ubuntu="1ubuntu1.32")

        result = run(*indexes(*NEWER_CURL), root=root)

        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertIn(
            "curl 7.81.0-1ubuntu1.32 (CURL_UBUNTU, c/tools/build-curl-ldap.sh): not published in jammy, "
            "jammy-updates or jammy-security; the newest is 7.81.0-1ubuntu1.31 (jammy-security)",
            result.stdout,
        )

    def test_a_new_upstream_release_names_the_tarball_hashes_too(self) -> None:
        newer = self.write("jammy-security.Sources", "Package: curl\nBinary: curl\nVersion: 7.88.1-10ubuntu0.22.04.1\n")

        result = run(*indexes(*CURRENT[:2], f"jammy-security={newer}"))

        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertIn(
            "set CURL_VERSION=7.88.1 and CURL_UBUNTU=10ubuntu0.22.04.1 in c/tools/build-curl-ldap.sh and "
            "CURL_SHA256 and CURL_DEBIAN_SHA256",
            result.stdout,
        )

    def test_backports_and_other_suites_do_not_count(self) -> None:
        result = run(*indexes(*CURRENT, f"jammy-backports={FIXTURES / 'jammy-backports.Packages'}"))

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertNotIn("7.88.1", result.stdout)

    def test_without_the_security_index_the_check_cannot_run(self) -> None:
        result = run(*indexes(*CURRENT[:2]))

        self.assertEqual(result.returncode, 2)
        self.assertIn("no apt index for jammy-security", result.stderr)
        self.assertEqual(result.stdout, "")

    def test_a_source_package_missing_from_the_indexes_cannot_pass(self) -> None:
        empty = self.write("jammy.Packages", "Package: zlib1g\nVersion: 1:1.2.11.dfsg-2ubuntu9\nSource: zlib\n")

        result = run(*indexes(f"jammy={empty}", f"jammy-updates={empty}", f"jammy-security={empty}"))

        self.assertEqual(result.returncode, 2)
        self.assertIn("no curl source package in the jammy indexes", result.stderr)

    def test_a_pin_missing_from_its_script_cannot_pass(self) -> None:
        root = self.fixture_root(curl_ubuntu=None)

        result = run(*indexes(*CURRENT), root=root)

        self.assertEqual(result.returncode, 2)
        self.assertIn("c/tools/build-curl-ldap.sh must set CURL_UBUNTU= once, found 0", result.stderr)

    def test_apt_indexes_keep_only_the_ubuntu_packages_and_sources_indexes(self) -> None:
        module = load_script()
        lists = "/var/lib/apt/lists/"
        files = {
            lists + "jammy-security_Packages.lz4": (FIXTURES / "jammy-updates.Packages").read_text(encoding="utf-8"),
            # A third-party repository (the PHP PPA setup-php adds) and a
            # non-package index publish a newer curl: neither may count.
            lists + "ppa_Packages.lz4": "Package: curl\nVersion: 7.88.1-1ppa1\n",
            lists + "jammy-security_Translation-en.lz4": "Package: curl\nVersion: 7.99.0-1\n",
        }
        listing = "".join(
            f"{identifier}\t{origin}\t{suite}\t{lists}{name}\n"
            for identifier, origin, suite, name in (
                ("Packages", "Ubuntu", "jammy-security", "jammy-security_Packages.lz4"),
                ("Packages", "LP-PPA-ondrej-php", "jammy", "ppa_Packages.lz4"),
                ("Translations", "Ubuntu", "jammy-security", "jammy-security_Translation-en.lz4"),
            )
        )
        calls = []

        def fake_run(command, **options):
            calls.append(command)
            if command[0] == "apt-get":
                return subprocess.CompletedProcess(command, 0, stdout=listing)
            if command[:2] == [module.APT_HELPER, "cat-file"] and command[2] in files:
                return subprocess.CompletedProcess(command, 0, stdout=files[command[2]])
            raise subprocess.CalledProcessError(100, command)

        with unittest.mock.patch.object(module.subprocess, "run", fake_run):
            found = module.apt_indexes()

        self.assertEqual([suite for suite, _ in found], ["jammy-security"])
        self.assertEqual(module.source_versions(found[0][1])["curl"], {"7.81.0-1ubuntu1.30"})
        self.assertEqual([command[2] for command in calls[1:]], [lists + "jammy-security_Packages.lz4"])

        # An index apt lists but cannot read stops the check (exit 2), never "current".
        del files[lists + "jammy-security_Packages.lz4"]
        with unittest.mock.patch.object(module.subprocess, "run", fake_run):
            with self.assertRaisesRegex(module.CheckError, "cannot read /var/lib/apt/lists/jammy-security_Packages.lz4"):
                module.apt_indexes()

    def test_every_ubuntu_source_pin_of_the_build_is_checked(self) -> None:
        module = load_script()
        checked = {pin.revision_var for pin in module.PINS}
        found = set()
        for script in sorted((ROOT / "c/tools").glob("*.sh")):
            found |= set(re.findall(r"(?m)^([A-Z0-9]+_UBUNTU)=", script.read_text(encoding="utf-8")))

        self.assertEqual(found - NOT_FROM_JAMMY, checked)
        for pin in module.PINS:
            for variable in (pin.upstream_var, pin.revision_var, pin.orig_hash_var, pin.debian_hash_var):
                module.read_pin(ROOT, pin.script, variable)

    def test_versions_follow_debian_ordering(self) -> None:
        compare = load_script().compare_versions
        older_newer = [
            ("7.81.0-1ubuntu1.9", "7.81.0-1ubuntu1.10"),
            ("7.81.0-1ubuntu1.30", "7.81.0-1ubuntu1.31"),
            ("1.1.34-4build2", "1.1.34-4ubuntu0.22.04.5"),
            ("7.81.0-1", "7.81.0-1ubuntu1"),
            ("1.0~rc1-1", "1.0-1"),
            ("2.30-0ubuntu0~22.04", "2.30-0ubuntu0"),
            ("2.0", "1:0.1"),
            ("1.0", "1.0+b1"),
        ]
        for older, newer in older_newer:
            with self.subTest(older=older, newer=newer):
                self.assertLess(compare(older, newer), 0)
                self.assertGreater(compare(newer, older), 0)
        self.assertEqual(compare("7.81.0-1ubuntu1.30", "7.81.0-1ubuntu1.30"), 0)
        self.assertEqual(compare("1.0-01", "1.0-1"), 0)

    def test_the_x86_64_release_build_runs_the_check_before_the_sdk(self) -> None:
        workflow = (ROOT / ".github/workflows/release-build.yml").read_text(encoding="utf-8")
        linux = workflow[: workflow.index("\n  build-macos:\n")]
        step = linux.index("      - name: Check the Ubuntu source package pins\n")
        self.assertLess(linux.index("          apt-get update\n"), step)
        self.assertLess(step, linux.index("      - name: Install the C toolchain and the PHP Embed SDK\n"))
        body = linux[step: linux.index("      - name:", step + 1)]
        self.assertIn("        if: matrix.variant == 'pgo'\n", body)
        self.assertIn("          PAM_RELEASE: ${{ inputs.release }}\n", body)
        # A tag fails on a pin behind; a pull request only gets the warning.
        self.assertIn(
            '          if test "${PAM_RELEASE}" = true; then\n'
            "            python3 scripts/check-ubuntu-source-pins.py\n"
            "          else\n"
            "            python3 scripts/check-ubuntu-source-pins.py --warn-only\n"
            "          fi\n",
            body,
        )
        self.assertIn("tests.test_ubuntu_source_pins", (ROOT / ".github/workflows/ci.yml").read_text(encoding="utf-8"))

    def write(self, name: str, text: str) -> Path:
        path = self.temporary_directory() / name
        path.write_text(text, encoding="utf-8")
        return path

    def fixture_root(self, curl_ubuntu: str | None) -> Path:
        root = self.temporary_directory()
        tools = root / "c/tools"
        tools.mkdir(parents=True)
        for script in (FIXTURES / "root/c/tools").iterdir():
            text = script.read_text(encoding="utf-8")
            if script.name == "build-curl-ldap.sh":
                replacement = f"CURL_UBUNTU={curl_ubuntu}\n" if curl_ubuntu else ""
                text = re.sub(r"(?m)^CURL_UBUNTU=.*\n", replacement, text)
            (tools / script.name).write_text(text, encoding="utf-8")
        return root

    def temporary_directory(self) -> Path:
        directory = tempfile.TemporaryDirectory(prefix="pam-ubuntu-pins-")
        self.addCleanup(directory.cleanup)
        return Path(directory.name)


if __name__ == "__main__":
    unittest.main()
