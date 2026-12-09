"""Pull request path filters of the heavy workflows.

ci.yml, security.yml, codeql.yml, laravel-compatibility.yml and
php-packages.yml skip a pull request that cannot affect them; push to main
always runs them. These tests keep a filter from dropping a file a job reads,
with the matching rules GitHub applies to `on.pull_request.paths`: patterns in
order, the last match wins, `!` excludes, `*` stops at `/` and `**` does not.
"""

from __future__ import annotations

import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
WORKFLOWS = ROOT / ".github" / "workflows"
C_WORKFLOWS = ("security.yml", "codeql.yml", "laravel-compatibility.yml")


def pull_request_paths(workflow: str) -> list[str] | None:
    """The `on.pull_request.paths` list of a workflow, or None without one."""
    text = (WORKFLOWS / workflow).read_text(encoding="utf-8")
    block = re.search(r"^  pull_request:\n((?:    .*\n|\s*#.*\n)*)", text, re.MULTILINE)
    if block is None:
        raise AssertionError(f"{workflow} does not run on pull_request")
    paths = re.search(r"^    paths:\n((?:      - .*\n)+)", block.group(1), re.MULTILINE)
    if paths is None:
        return None
    return [line.split("- ", 1)[1].strip().strip("'\"") for line in paths.group(1).splitlines()]


def glob_regex(pattern: str) -> re.Pattern[str]:
    parts = []
    index = 0
    while index < len(pattern):
        if pattern.startswith("**", index):
            parts.append(".*")
            index += 2
        elif pattern[index] == "*":
            parts.append("[^/]*")
            index += 1
        elif pattern[index] == "?":
            parts.append("[^/]")
            index += 1
        else:
            parts.append(re.escape(pattern[index]))
            index += 1
    return re.compile("".join(parts))


def runs_for(workflow: str, path: str) -> bool:
    patterns = pull_request_paths(workflow)
    if patterns is None:
        return True
    included = False
    for pattern in patterns:
        negated = pattern.startswith("!")
        if glob_regex(pattern[1:] if negated else pattern).fullmatch(path):
            included = not negated
    return included


def docs_read_by_ci() -> set[str]:
    """docs/ files named in ci.yml and in the Python tests it runs."""
    sources = [WORKFLOWS / "ci.yml"]
    sources += [test for test in (ROOT / "tests").glob("test_*.py") if test.name != Path(__file__).name]
    found = set()
    for source in sources:
        for match in re.findall(r"docs/[A-Za-z0-9_./-]*[A-Za-z0-9_]", source.read_text(encoding="utf-8")):
            # A directory (docs/schemas) stands for the files under it.
            found.add(match if "." in Path(match).name else f"{match}/any.json")
    return found


class CiPathFilterTest(unittest.TestCase):
    def test_ci_keeps_every_doc_it_reads(self) -> None:
        docs = docs_read_by_ci()
        self.assertIn("docs/cli-reference.md", docs)
        for path in sorted(docs):
            with self.subTest(path=path):
                self.assertTrue(runs_for("ci.yml", path), f"ci.yml reads {path} but skips pull requests that change it")

    def test_ci_keeps_the_packages_a_source_checkout_starter_resolves(self) -> None:
        # pam init in this checkout offers packages/* as a path repository
        # (Scaffold::localPackagesRepository); the API starter resolves Nimbus
        # and the base packages from there, and compat/composer-smoke scans
        # packages/nimbus and packages/contracts.
        scaffold = (ROOT / "c/cli/src/Init/Scaffold.php").read_text(encoding="utf-8")
        base = re.search(r"\$packages = \[\n(.*?)\];", scaffold, re.DOTALL)
        self.assertIsNotNone(base)
        folders = re.findall(r"=> '([a-z0-9-]+)'", base.group(1))
        self.assertIn("nimbus", folders)
        for folder in folders + ["octane", "skeleton"]:
            with self.subTest(folder=folder):
                self.assertTrue(runs_for("ci.yml", f"packages/{folder}/composer.json"))
                self.assertTrue(runs_for("ci.yml", f"packages/{folder}/src/Any.php"))

    def test_ci_skips_integration_packages_and_prose_docs(self) -> None:
        for path in ("packages/nimbus-admin/CHANGELOG.md", "packages/nimbus-audit/src/AuditLog.php", "docs/nimbus/admin.md"):
            with self.subTest(path=path):
                self.assertFalse(runs_for("ci.yml", path))
        for path in ("c/src/server.c", "runtime/bootstrap.php", "tests/e2e/run.sh", ".github/workflows/ci.yml", "CHANGELOG.md"):
            with self.subTest(path=path):
                self.assertTrue(runs_for("ci.yml", path))

    def test_c_workflows_run_for_c_changes_and_skip_packages_and_docs(self) -> None:
        for workflow in C_WORKFLOWS:
            for path in (
                "c/src/server.c",
                "c/tests/stress/netfuzz.py",
                "native/pam_php.c",
                "runtime/bootstrap.php",
                "scripts/build-c.sh",
                "compat/laravel-smoke/composer.lock",
                ".github/scripts/install-c-build-deps.sh",
                f".github/workflows/{workflow}",
            ):
                with self.subTest(workflow=workflow, path=path):
                    self.assertTrue(runs_for(workflow, path))
            for path in ("packages/nimbus/composer.lock", "packages/nimbus-admin/CHANGELOG.md", "docs/nimbus/admin.md", "CHANGELOG.md"):
                with self.subTest(workflow=workflow, path=path):
                    self.assertFalse(runs_for(workflow, path))

    def test_php_packages_run_for_packages_and_runtime_classes(self) -> None:
        for path in ("packages/nimbus-admin/src/Admin/AdminController.php", "runtime/bootstrap.php", ".github/workflows/php-packages.yml"):
            with self.subTest(path=path):
                self.assertTrue(runs_for("php-packages.yml", path))
        for path in ("c/src/server.c", "docs/nimbus/admin.md", "tests/e2e/run.sh"):
            with self.subTest(path=path):
                self.assertFalse(runs_for("php-packages.yml", path))

    def test_required_gates_always_report_and_check_the_docs_links(self) -> None:
        # The ruleset requires these checks: a path filter would leave them pending.
        self.assertIsNone(pull_request_paths("required-gates.yml"))
        gates = (WORKFLOWS / "required-gates.yml").read_text(encoding="utf-8")
        required_ci = gates.split("\n  octane:\n", 1)[0]
        self.assertIn("run: python3 scripts/check-docs.py", required_ci)

    def test_the_matcher_follows_the_github_rules(self) -> None:
        self.assertTrue(glob_regex("*.md").fullmatch("README.md"))
        self.assertFalse(glob_regex("*.md").fullmatch("docs/README.md"))
        self.assertTrue(glob_regex("**").fullmatch("a/b/c.txt"))
        self.assertTrue(glob_regex("packages/nimbus-*/**").fullmatch("packages/nimbus-2fa/src/TwoFactor.php"))
        self.assertFalse(glob_regex("packages/nimbus-*/**").fullmatch("packages/nimbus/src/App.php"))


if __name__ == "__main__":
    unittest.main()
