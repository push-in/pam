""".github/audit/composer-audit-gate.py and the workflows that run it (board #910).

An advisory in a CI-only fixture is a warning in a pull request that leaves
the fixture and the audit alone; everything else keeps failing.
"""

import contextlib
import importlib.util
import io
import json
import os
import re
import stat
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SCRIPT = ROOT / ".github/audit/composer-audit-gate.py"
SPEC = importlib.util.spec_from_file_location("composer_audit_gate", SCRIPT)
assert SPEC is not None and SPEC.loader is not None
GATE = importlib.util.module_from_spec(SPEC)
# The dataclasses of the script look their module up while it loads.
sys.modules[SPEC.name] = GATE
SPEC.loader.exec_module(GATE)

CLEAN = json.dumps({"advisories": [], "abandoned": [], "filter": [], "cooldown": []})
ADVISORY = {
    "advisoryId": "PKSA-p55t-9wkx-qkz1",
    "packageName": "slim/slim",
    "affectedVersions": ">=4.0.0,<4.15.1",
    "title": "Slim: example advisory",
    "cve": "CVE-2026-12345",
    "link": "https://example.invalid/advisory",
    "reportedAt": "2026-12-19T00:00:00+00:00",
    "sources": [],
    "severity": "medium",
}
VULNERABLE = json.dumps({"advisories": {"slim/slim": [ADVISORY]}, "abandoned": [], "filter": [], "cooldown": []})
ABANDONED = json.dumps({
    "advisories": [],
    "abandoned": {"pushinbr/pam-psr": "pushinbr/pam-http-psr"},
    "filter": [],
    "cooldown": [],
})


def workflow(name: str) -> str:
    return (ROOT / ".github/workflows" / name).read_text(encoding="utf-8")


def job_block(text: str, job_name: str) -> str:
    """The lines of the job whose `name:` is job_name, up to the next job."""
    start = text.index(f"    name: {job_name}\n")
    following = re.search(r"\n  [a-z][a-z0-9_-]*:\n", text[start:])
    return text[start:start + following.start()] if following else text[start:]


class WarnListTest(unittest.TestCase):
    """Condition 1: a fixed list; any other lock blocks."""

    def test_the_warning_list_is_exactly_the_three_fixtures(self) -> None:
        self.assertEqual(
            ("compat/composer-smoke", "compat/laravel-smoke", "compat/symfony-smoke"),
            GATE.WARN_FIXTURES,
        )
        self.assertFalse(any("*" in entry or entry.startswith("packages") for entry in GATE.WARN_FIXTURES))

    def test_a_lock_off_the_list_blocks_in_a_pull_request(self) -> None:
        for directory in (
            "compat/new-fixture",
            "compat/laravel-smoke-next",
            "compat",
            "packages/nimbus",
            "packages/octane",
            "packages/http-psr",
            "packages/new-package",
        ):
            with self.subTest(directory=directory):
                self.assertFalse(GATE.warn_only(directory, "pull_request", ["README.md"]))

    def test_a_listed_fixture_untouched_by_the_pull_request_warns(self) -> None:
        for directory in GATE.WARN_FIXTURES:
            with self.subTest(directory=directory):
                self.assertTrue(GATE.warn_only(directory, "pull_request", ["c/src/http.c", "README.md"]))
        self.assertEqual("compat/laravel-smoke", GATE.normalize_dir("./compat/laravel-smoke/"))


class PathConditionTest(unittest.TestCase):
    """Condition 2: touching the fixture, a workflow or the audit blocks."""

    def test_any_file_of_the_fixture_blocks_it(self) -> None:
        for changed in (
            "compat/laravel-smoke/composer.lock",
            "compat/laravel-smoke/composer.json",
            "compat/laravel-smoke/phpunit.xml",
            "compat/laravel-smoke/tests/Feature/SmokeTest.php",
        ):
            with self.subTest(changed=changed):
                self.assertFalse(GATE.warn_only("compat/laravel-smoke", "pull_request", [changed]))
        # Another fixture's change does not affect this one.
        self.assertTrue(GATE.warn_only("compat/composer-smoke", "pull_request", ["compat/laravel-smoke/composer.lock"]))

    def test_workflows_and_the_audit_script_block_every_fixture(self) -> None:
        for changed in (
            ".github/workflows/required-gates.yml",
            ".github/workflows/security.yml",
            ".github/workflows/ci.yml",
            ".github/scripts/anything.sh",
            ".github/audit/composer-audit-gate.py",
        ):
            for directory in GATE.WARN_FIXTURES:
                with self.subTest(changed=changed, directory=directory):
                    self.assertFalse(GATE.warn_only(directory, "pull_request", [changed]))

    def test_only_a_pull_request_with_known_changes_warns(self) -> None:
        for event in ("push", "schedule", "workflow_dispatch", "", "pull_request_target"):
            with self.subTest(event=event):
                self.assertFalse(GATE.warn_only("compat/laravel-smoke", event, ["README.md"]))
        self.assertFalse(GATE.warn_only("compat/laravel-smoke", "pull_request", None))

    def test_the_changes_are_read_from_the_merge_commit(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            repo = Path(directory)

            def git(*args: str) -> None:
                subprocess.run(["git", *args], cwd=repo, check=True, capture_output=True)

            git("init", "-q", "-b", "main")
            git("config", "user.email", "ci@example.invalid")
            git("config", "user.name", "CI")
            (repo / "base.txt").write_text("base\n")
            git("add", ".")
            git("commit", "-q", "-m", "base")
            self.assertIsNone(GATE.pull_request_changes(repo), "a commit with one parent is not a merge")
            git("checkout", "-q", "-b", "topic")
            (repo / "compat").mkdir()
            (repo / "compat/note.txt").write_text("x\n")
            git("add", ".")
            git("commit", "-q", "-m", "topic")
            git("checkout", "-q", "main")
            (repo / "other.txt").write_text("y\n")
            git("add", ".")
            git("commit", "-q", "-m", "main moved")
            git("merge", "-q", "--no-ff", "-m", "merge", "topic")
            self.assertEqual(["compat/note.txt"], GATE.pull_request_changes(repo))
            # A file moved out of a fixture shows its old path too.
            git("checkout", "-q", "topic")
            git("mv", "compat/note.txt", "moved.txt")
            git("commit", "-q", "-m", "move")
            git("checkout", "-q", "main")
            git("merge", "-q", "--no-ff", "-m", "merge 2", "topic")
            git("config", "diff.renames", "true")
            self.assertEqual(["compat/note.txt", "moved.txt"], GATE.pull_request_changes(repo))


class AuditResultTest(unittest.TestCase):
    """Condition 3: findings come only from Composer's JSON; anything else fails."""

    def test_clean_and_vulnerable_reports(self) -> None:
        self.assertFalse(GATE.parse_audit(0, CLEAN, abandoned_fails=True).findings)
        result = GATE.parse_audit(1, VULNERABLE, abandoned_fails=True)
        self.assertTrue(result.findings)
        self.assertEqual(["PKSA-p55t-9wkx-qkz1"], [entry["advisoryId"] for entry in result.advisories])
        # PHP encodes a list with gaps as an object.
        gaps = json.dumps({"advisories": {"slim/slim": {"1": ADVISORY}}, "abandoned": []})
        self.assertEqual(1, len(GATE.parse_audit(1, gaps, abandoned_fails=True).advisories))

    def test_abandoned_packages_follow_the_abandoned_option(self) -> None:
        self.assertFalse(GATE.parse_audit(0, ABANDONED, abandoned_fails=False).findings)
        # Composer 2.11 exits 1; up to 2.10 the abandoned bit is 2.
        self.assertTrue(GATE.parse_audit(1, ABANDONED, abandoned_fails=True).findings)
        self.assertTrue(GATE.parse_audit(2, ABANDONED, abandoned_fails=True).findings)
        for returncode in (1, 2):
            with self.subTest(returncode=returncode), self.assertRaises(GATE.AuditError):
                # Reported only, yet a failure: not explained by the report.
                GATE.parse_audit(returncode, ABANDONED, abandoned_fails=False)

    def test_composer_bitmask_needs_each_finding_it_claims(self) -> None:
        """Composer up to 2.10: 1 advisories, 2 abandoned, 3 both."""
        both = json.dumps({"advisories": {"slim/slim": [ADVISORY]}, "abandoned": {"x/old": None}})
        result = GATE.parse_audit(3, both, abandoned_fails=True)
        self.assertTrue(result.findings)
        self.assertEqual(1, len(result.advisories))
        self.assertEqual({"x/old": None}, result.abandoned)
        cases = [
            (2, VULNERABLE, True, "abandoned bit, no abandoned package"),
            (3, VULNERABLE, True, "both bits, no abandoned package"),
            (3, ABANDONED, False, "both bits, abandoned only reported"),
            (3, CLEAN, True, "both bits, nothing reported"),
            (4, both, True, "a bit Composer does not use"),
        ]
        for returncode, stdout, abandoned_fails, why in cases:
            with self.subTest(why=why), self.assertRaises(GATE.AuditError):
                GATE.parse_audit(returncode, stdout, abandoned_fails=abandoned_fails)

    def test_a_broken_audit_is_an_error(self) -> None:
        cases = [
            (100, "", "network: Composer exits 100 with no JSON"),
            (1, "", "an exception, no JSON"),
            (1, "In HttpDownloader.php line 330:", "an error message"),
            (0, "[]", "JSON that is not a report"),
            (0, json.dumps({"abandoned": []}), "no advisories key"),
            (1, CLEAN, "a failure with nothing reported"),
            (2, CLEAN, "the abandoned bit with nothing reported"),
            (5, CLEAN, "an unknown exit code"),
            (0, json.dumps({"advisories": [], "unreachable-repositories": ["https://repo.packagist.org"]}), "unreachable"),
            (1, json.dumps({"advisories": "x"}), "a malformed advisories value"),
        ]
        for returncode, stdout, why in cases:
            with self.subTest(why=why):
                with self.assertRaises(GATE.AuditError):
                    GATE.parse_audit(returncode, stdout, abandoned_fails=True)


class GateRunTest(unittest.TestCase):
    """The script end to end, against a stand-in composer."""

    def setUp(self) -> None:
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.root = Path(self.directory.name)
        self.calls = self.root / "calls"
        self.changed = self.root / "changed.txt"
        self.changed.write_text("c/src/http.c\n")
        self.summary = self.root / "summary.md"
        delay = GATE.RETRY_DELAY_SECONDS
        GATE.RETRY_DELAY_SECONDS = 0
        self.addCleanup(setattr, GATE, "RETRY_DELAY_SECONDS", delay)

    def composer(self, *outputs: tuple[int, str]) -> str:
        """A composer that answers each call with the next (exit code, stdout)."""
        answers = self.root / "answers.json"
        answers.write_text(json.dumps(outputs))
        stub = self.root / "composer"
        stub.write_text(
            "#!/usr/bin/env python3\n"
            "import json, sys\n"
            f"calls = {str(self.calls)!r}\n"
            "open(calls, 'a').write(' '.join(sys.argv[1:]) + '\\n')\n"
            "n = sum(1 for _ in open(calls))\n"
            f"answers = json.load(open({str(answers)!r}))\n"
            "code, out = answers[min(n, len(answers)) - 1]\n"
            "sys.stdout.write(out)\n"
            "sys.stderr.write('stderr of call %d\\n' % n)\n"
            "sys.exit(code)\n"
        )
        stub.chmod(stub.stat().st_mode | stat.S_IXUSR)
        return str(stub)

    def run_gate(self, composer: str, directory: str, event: str, *extra: str) -> tuple[int, str]:
        output = io.StringIO()
        previous = os.environ.get("GITHUB_STEP_SUMMARY")
        os.environ["GITHUB_STEP_SUMMARY"] = str(self.summary)
        try:
            with contextlib.redirect_stdout(output), contextlib.redirect_stderr(io.StringIO()):
                code = GATE.main([
                    f"--working-dir={directory}",
                    f"--event={event}",
                    f"--changed-files={self.changed}",
                    f"--composer={composer}",
                    *extra,
                ])
        finally:
            if previous is None:
                os.environ.pop("GITHUB_STEP_SUMMARY", None)
            else:
                os.environ["GITHUB_STEP_SUMMARY"] = previous
        return code, output.getvalue()

    def test_an_advisory_in_an_untouched_fixture_warns_in_a_pull_request(self) -> None:
        code, output = self.run_gate(self.composer((1, VULNERABLE)), "compat/laravel-smoke", "pull_request")
        self.assertEqual(0, code)
        self.assertIn("::warning title=composer audit (compat/laravel-smoke)::PKSA-p55t-9wkx-qkz1 slim/slim CVE-2026-12345", output)
        summary = self.summary.read_text()
        self.assertIn("**warning**", summary)
        self.assertIn("PKSA-p55t-9wkx-qkz1", summary)
        self.assertEqual(
            "audit --working-dir=compat/laravel-smoke --format=json --no-interaction --locked\n",
            self.calls.read_text(),
        )

    def test_the_same_advisory_fails_on_main_and_at_night_with_an_owner(self) -> None:
        for event in ("push", "schedule", "workflow_dispatch"):
            with self.subTest(event=event):
                self.summary.unlink(missing_ok=True)
                code, output = self.run_gate(self.composer((1, VULNERABLE)), "compat/laravel-smoke", event)
                self.assertEqual(1, code)
                self.assertIn("::error title=composer audit (compat/laravel-smoke)::PKSA-p55t-9wkx-qkz1", output)
                summary = self.summary.read_text()
                self.assertIn("`tipo:security`, `area:core` and the advisory ID", summary)
                self.assertIn("next release train", summary)

    def test_a_pull_request_that_changes_the_fixture_fails(self) -> None:
        self.changed.write_text("compat/laravel-smoke/phpunit.xml\n")
        code, output = self.run_gate(self.composer((1, VULNERABLE)), "compat/laravel-smoke", "pull_request")
        self.assertEqual(1, code)
        self.assertIn("::error ", output)

    def test_an_advisory_in_a_published_package_always_fails(self) -> None:
        """Condition 6."""
        for directory in ("packages/nimbus", "packages/octane", "packages/http-psr", "packages/http-testing"):
            for event in ("pull_request", "push", "schedule"):
                with self.subTest(directory=directory, event=event):
                    code, output = self.run_gate(self.composer((1, VULNERABLE)), directory, event)
                    self.assertEqual(1, code)
                    self.assertIn("::error ", output)

    def test_a_broken_audit_fails_even_where_advisories_warn(self) -> None:
        self.calls.unlink(missing_ok=True)
        code, output = self.run_gate(
            self.composer((100, ""), (100, ""), (100, ""), (0, CLEAN)),
            "compat/laravel-smoke",
            "pull_request",
        )
        self.assertEqual(1, code)
        self.assertIn("::error title=composer audit (compat/laravel-smoke)::composer audit exited with 100", output)
        self.assertEqual(3, len(self.calls.read_text().splitlines()), "three attempts, then it fails")

    def test_an_abandoned_package_bitmask_warns_once_in_a_pull_request(self) -> None:
        """Composer up to 2.10 exits 2 (abandoned) or 3 (with an advisory)."""
        both = json.dumps({"advisories": {"slim/slim": [ADVISORY]}, "abandoned": {"x/old": None}})
        for returncode, stdout in ((2, ABANDONED), (3, both)):
            with self.subTest(returncode=returncode):
                self.calls.unlink(missing_ok=True)
                code, output = self.run_gate(self.composer((returncode, stdout)), "compat/laravel-smoke", "pull_request")
                self.assertEqual(0, code)
                self.assertIn("::warning ", output)
                self.assertNotIn("::error", output)
                self.assertEqual(1, len(self.calls.read_text().splitlines()), "a finding is never retried")
                code, output = self.run_gate(self.composer((returncode, stdout)), "compat/laravel-smoke", "push")
                self.assertEqual(1, code)
                self.assertIn("::error ", output)

    def test_a_transient_error_is_retried(self) -> None:
        code, output = self.run_gate(self.composer((100, ""), (0, CLEAN)), "packages/nimbus", "push")
        self.assertEqual(0, code)
        self.assertIn("no security vulnerability advisories found", output)
        self.assertEqual(2, len(self.calls.read_text().splitlines()))

    def test_options_reach_composer(self) -> None:
        self.run_gate(self.composer((0, ABANDONED)), "compat/composer-smoke", "push", "--abandoned=report")
        self.run_gate(self.composer((0, CLEAN)), "packages/octane", "push", "--no-locked")
        self.assertEqual(
            [
                "audit --working-dir=compat/composer-smoke --format=json --no-interaction --locked --abandoned=report",
                "audit --working-dir=packages/octane --format=json --no-interaction",
            ],
            self.calls.read_text().splitlines(),
        )

    def test_advisory_text_cannot_inject_workflow_commands(self) -> None:
        hostile = dict(ADVISORY, title="x\n::add-mask::secret\r\n::error::fake %0A", packageName="evil/pkg\n::warning::x")
        report = json.dumps({"advisories": {"evil/pkg": [hostile]}, "abandoned": []})
        code, output = self.run_gate(self.composer((1, report)), "compat/laravel-smoke", "pull_request")
        self.assertEqual(0, code)
        lines = output.splitlines()
        self.assertEqual(1, len([line for line in lines if line.startswith("::")]), output)
        self.assertNotIn("\n::add-mask::", output)
        self.assertIn("(invalid package name)", output)
        self.assertIn("%250A", output)
        summary = self.summary.read_text()
        self.assertNotIn("\n::", summary)


class WorkflowTest(unittest.TestCase):
    """The workflows run every audit through the gate (conditions 1, 5, 6)."""

    JOBS = (("required-gates.yml", "Required security"), ("security.yml", "Dependency audit"))

    def test_every_audit_goes_through_the_gate(self) -> None:
        for name, job in self.JOBS:
            with self.subTest(workflow=name):
                block = job_block(workflow(name), job)
                self.assertNotRegex(block, r"(?m)^\s*(audit_with_retry|composer audit)\b")
                self.assertIn("fetch-depth: 2", block)
                self.assertIn('exit "${status}"', block)
                audited = re.findall(r"composer-audit-gate\.py --working-dir=\"?([^\s\"]+)", block)
                self.assertIn("compat/composer-smoke", audited)
                self.assertIn("compat/laravel-smoke", audited)
                self.assertIn("compat/symfony-smoke", audited, "condition 5: the symfony fixture is audited")
                self.assertIn("packages/octane", audited)
                self.assertTrue(
                    "packages/nimbus" in audited or "packages/nimbus" in block,
                    "condition 6: the published packages are audited",
                )
                for line in block.splitlines():
                    if "python3 .github/audit/composer-audit-gate.py" in line and "|| status=1" not in line:
                        self.fail(f"a gate call does not count its failure: {line.strip()}")

    def test_only_composer_smoke_reports_abandoned_packages_among_the_fixtures(self) -> None:
        for name, job in self.JOBS:
            block = job_block(workflow(name), job)
            for line in block.splitlines():
                if "python3 .github/audit/composer-audit-gate.py" in line and "compat/" in line:
                    with self.subTest(workflow=name, line=line.strip()):
                        self.assertEqual("compat/composer-smoke" in line, "--abandoned=report" in line)

    def test_the_required_job_tests_the_gate(self) -> None:
        block = job_block(workflow("required-gates.yml"), "Required security")
        self.assertIn("python3 -m unittest tests.test_composer_audit_workflow", block)
        self.assertLess(
            block.index("tests.test_composer_audit_workflow"),
            block.index("composer-audit-gate.py --working-dir"),
        )

    def test_each_fixture_on_the_list_exists_and_has_a_lock(self) -> None:
        for directory in GATE.WARN_FIXTURES:
            with self.subTest(directory=directory):
                self.assertTrue((ROOT / directory / "composer.lock").is_file())


if __name__ == "__main__":
    unittest.main()
