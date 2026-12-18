"""The PAM Octane bridge is tested from its pinned release, not a copy.

pushinbr/pam-octane lives in push-in/pam-octane (ADR 0007 of the team board).
scripts/pam-octane-checkout.sh checks out the release this repository pins,
and every workflow and benchmark that needs the driver goes through it. These
tests keep a second copy from coming back, keep the workflows on the pinned
checkout and the runtime of the commit under test, and run the script against
a local repository.
"""

from __future__ import annotations

import os
import re
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
WORKFLOWS = ROOT / ".github" / "workflows"
SCRIPT = ROOT / "scripts" / "pam-octane-checkout.sh"
CHECKOUT = "scripts/pam-octane-checkout.sh"


def tracked_files() -> list[str]:
    out = subprocess.run(["git", "ls-files"], cwd=ROOT, check=True, capture_output=True, text=True)
    return out.stdout.splitlines()


def job_blocks(workflow: str) -> dict[str, str]:
    """The text of each job of a workflow, by job id."""
    text = (WORKFLOWS / workflow).read_text(encoding="utf-8")
    jobs = text.split("\njobs:\n", 1)[1]
    blocks: dict[str, str] = {}
    for match in re.finditer(r"^  ([A-Za-z0-9_-]+):\n((?:(?:    .*|\s*)\n)*)", jobs, re.MULTILINE):
        blocks[match.group(1)] = match.group(2)
    return blocks


def git(cwd: Path, *args: str) -> str:
    env = {**os.environ, "GIT_AUTHOR_NAME": "t", "GIT_AUTHOR_EMAIL": "t@example.invalid",
           "GIT_COMMITTER_NAME": "t", "GIT_COMMITTER_EMAIL": "t@example.invalid"}
    out = subprocess.run(["git", *args], cwd=cwd, check=True, capture_output=True, text=True, env=env)
    return out.stdout.strip()


class NoMonorepoCopyTest(unittest.TestCase):
    def test_the_package_is_not_in_the_tree(self) -> None:
        files = tracked_files()
        self.assertFalse([f for f in files if f.startswith("packages/octane/")])
        for name in files:
            if name in ("CHANGELOG.md", "tests/test_pam_octane_checkout.py") or name.startswith("changelog.d/"):
                continue
            path = ROOT / name
            if path.suffix not in (".md", ".yml", ".yaml", ".sh", ".py", ".php", ".json", "") or not path.is_file():
                continue
            with self.subTest(file=name):
                self.assertNotIn("packages/octane", path.read_text(encoding="utf-8", errors="replace"))

    def test_the_pin_is_a_release_tag_and_its_commit(self) -> None:
        script = SCRIPT.read_text(encoding="utf-8")
        self.assertRegex(script, r"(?m)^pinned_ref=v\d+\.\d+\.\d+$")
        self.assertRegex(script, r"(?m)^pinned_commit=[0-9a-f]{40}$")


class WorkflowsUseThePinnedReleaseTest(unittest.TestCase):
    def test_every_job_that_reads_the_driver_checks_it_out_first(self) -> None:
        seen = 0
        for workflow in sorted(WORKFLOWS.glob("*.yml")):
            for job, block in job_blocks(workflow.name).items():
                if ".pam-octane" not in block and "octane-readiness/run-local.sh" not in block:
                    continue
                seen += 1
                # The steps, without the job's defaults (working-directory):
                # the checkout comes before the first step that reads it.
                steps = "\n".join(
                    line for line in block.split("\n    steps:\n", 1)[1].splitlines() if not line.lstrip().startswith("#")
                )
                uses = [i for i in (steps.find(".pam-octane"), steps.find("octane-readiness/run-local.sh")) if i >= 0]
                with self.subTest(workflow=workflow.name, job=job):
                    self.assertIn(CHECKOUT, steps)
                    if uses:
                        self.assertLess(steps.index(CHECKOUT), min(uses))
        # octane.yml (2), octane-readiness.yml, required-gates.yml (octane),
        # security.yml, evidence.yml and release-build.yml.
        self.assertGreaterEqual(seen, 7)

    def test_required_gate_keeps_its_name_and_tests_this_runtime(self) -> None:
        octane = job_blocks("required-gates.yml")["octane"]
        # The ruleset requires this check by name.
        self.assertIn("name: Required PAM Octane", octane)
        self.assertIn("PAM_RUNTIME_DIR: ${{ github.workspace }}/runtime", octane)
        self.assertIn("working-directory: .pam-octane", octane)
        self.assertIn("run: composer verify", octane)

    def test_octane_tests_run_on_this_runtime(self) -> None:
        test = job_blocks("octane.yml")["test"]
        self.assertIn("PAM_RUNTIME_DIR: ${{ github.workspace }}/runtime", test)
        for php in ("8.4", "8.5", "8.6"):
            self.assertIn(f"- php: '{php}'", test)
        release = (WORKFLOWS / "release-build.yml").read_text(encoding="utf-8")
        self.assertIn('PAM_RUNTIME_DIR="${PWD}/runtime" composer --working-dir=.pam-octane verify', release)

    def test_a_pin_change_runs_the_octane_workflows(self) -> None:
        for workflow in ("octane.yml", "octane-readiness.yml"):
            with self.subTest(workflow=workflow):
                self.assertIn("- 'scripts/pam-octane-checkout.sh'", (WORKFLOWS / workflow).read_text(encoding="utf-8"))


class CheckoutScriptTest(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        base = Path(self.tmp.name)
        self.upstream = base / "upstream"
        self.upstream.mkdir()
        git(self.upstream, "init", "-q", "-b", "main")
        (self.upstream / "composer.json").write_text('{"name": "pushinbr/pam-octane"}\n')
        git(self.upstream, "add", ".")
        git(self.upstream, "commit", "-q", "-m", "one")
        git(self.upstream, "tag", "v9.0.0")
        self.first = git(self.upstream, "rev-parse", "HEAD")
        (self.upstream / "README.md").write_text("two\n")
        git(self.upstream, "add", ".")
        git(self.upstream, "commit", "-q", "-m", "two")
        self.second = git(self.upstream, "rev-parse", "HEAD")
        self.dest = base / "checkout"

    def tearDown(self) -> None:
        self.tmp.cleanup()

    def run_script(self, **env: str) -> subprocess.CompletedProcess[str]:
        full = {k: v for k, v in os.environ.items() if not k.startswith("PAM_OCTANE_")}
        full.update(PAM_OCTANE_REPO=str(self.upstream), **env)
        return subprocess.run(["sh", str(SCRIPT), str(self.dest)], capture_output=True, text=True, env=full)

    def test_checks_out_the_tag_at_its_commit_and_prints_the_path(self) -> None:
        result = self.run_script(PAM_OCTANE_REF="v9.0.0", PAM_OCTANE_COMMIT=self.first)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout, f"{self.dest}\n")
        self.assertEqual(git(self.dest, "rev-parse", "HEAD"), self.first)
        self.assertFalse((self.dest / "README.md").exists())

    def test_a_moved_tag_fails(self) -> None:
        self.assertEqual(self.run_script(PAM_OCTANE_REF="v9.0.0", PAM_OCTANE_COMMIT=self.first).returncode, 0)
        git(self.upstream, "tag", "-f", "v9.0.0", self.second)
        result = self.run_script(PAM_OCTANE_REF="v9.0.0", PAM_OCTANE_COMMIT=self.first)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn(f"pam-octane v9.0.0 is {self.second}, expected {self.first}", result.stderr)
        self.assertEqual(result.stdout, "")

    def test_switching_refs_keeps_vendor_and_drops_other_files(self) -> None:
        self.assertEqual(self.run_script(PAM_OCTANE_REF="main").returncode, 0)
        self.assertEqual(git(self.dest, "rev-parse", "HEAD"), self.second)
        (self.dest / "vendor").mkdir()
        (self.dest / "vendor" / "autoload.php").write_text("<?php\n")
        (self.dest / "stray.txt").write_text("x\n")
        result = self.run_script(PAM_OCTANE_REF="v9.0.0")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(git(self.dest, "rev-parse", "HEAD"), self.first)
        self.assertTrue((self.dest / "vendor" / "autoload.php").is_file())
        self.assertFalse((self.dest / "stray.txt").exists())
        self.assertFalse((self.dest / "README.md").exists())

    def test_an_existing_checkout_is_only_printed(self) -> None:
        local = Path(self.tmp.name) / "local"
        local.mkdir()
        (local / "composer.json").write_text("{}\n")
        result = self.run_script(PAM_OCTANE_DIR=str(local))
        self.assertEqual((result.returncode, result.stdout), (0, f"{local}\n"))
        self.assertFalse(self.dest.exists())
        result = self.run_script(PAM_OCTANE_DIR=str(Path(self.tmp.name) / "missing"))
        self.assertNotEqual(result.returncode, 0)


if __name__ == "__main__":
    unittest.main()
