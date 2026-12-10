"""compat/composer-audit-resolved.py against a stub `composer`.

The stub answers `audit`, `show <package>` and `show --all <package>` from a
JSON file, so each case fixes what Composer would report and checks the exit
status and the lines the audit prints.
"""

from __future__ import annotations

import json
import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SCRIPT = ROOT / "compat" / "composer-audit-resolved.py"

STUB = """#!/usr/bin/env python3
import json, os, sys
args = sys.argv[1:]
answers = json.load(open(os.environ["STUB_ANSWERS"]))
with open(os.environ["STUB_LOG"], "a") as log:
    log.write(" ".join(args) + "\\n")
if args[0] == "audit":
    answer = answers["audit"]
elif "--all" in args:
    answer = {"versions": answers["published"]}
else:
    answer = {"versions": [answers["resolved"]]}
if answer is None:
    print("curl error 28 while downloading", file=sys.stderr)
    sys.exit(100)
print(json.dumps(answer))
sys.exit(1 if args[0] == "audit" and answer.get("advisories") else 0)
"""

PUBLISHED = ["13.x-dev", "v13.46.0", "v13.45.0", "12.x-dev", "v12.76.0", "v12.75.0", "v12.76.0-RC1", "v11.57.2"]


def advisory(package: str, identifier: str, ghsa: str, affected: str) -> dict[str, object]:
    return {
        "advisoryId": identifier,
        "packageName": package,
        "affectedVersions": affected,
        "title": f"title of {identifier}",
        "severity": "medium",
        "sources": [{"name": "GitHub", "remoteId": ghsa}],
    }


LARAVEL_BRANCHES = advisory("laravel/framework", "PKSA-h3t8-9js4-fnmt", "GHSA-fm9p-5jp3-v552", "<12.76.0|<13.46.0")
GUZZLE = advisory("guzzlehttp/guzzle", "PKSA-3vmw-783p-b41f", "GHSA-q8xj-qg45-4pvq", "<7.17.4|>=8.0.0,<8.6.4")


class ComposerAuditResolvedTest(unittest.TestCase):
    def run_audit(self, answers: dict[str, object], *args: str) -> tuple[subprocess.CompletedProcess[str], list[str]]:
        with tempfile.TemporaryDirectory() as directory:
            bin_dir = Path(directory) / "bin"
            bin_dir.mkdir()
            stub = bin_dir / "composer"
            stub.write_text(STUB.replace("#!/usr/bin/env python3", f"#!{sys.executable}"), encoding="utf-8")
            stub.chmod(0o755)
            (Path(directory) / "answers.json").write_text(json.dumps(answers), encoding="utf-8")
            log = Path(directory) / "calls.log"
            environment = {
                **os.environ,
                "PATH": f"{bin_dir}{os.pathsep}{os.environ['PATH']}",
                "STUB_ANSWERS": str(Path(directory) / "answers.json"),
                "STUB_LOG": str(log),
            }
            result = subprocess.run(
                [sys.executable, str(SCRIPT), *args],
                capture_output=True,
                text=True,
                env=environment,
                check=False,
                timeout=60,
            )
            calls = log.read_text(encoding="utf-8").splitlines() if log.exists() else []
        return result, calls

    def test_clean_graph_passes(self) -> None:
        result, calls = self.run_audit({"audit": {"advisories": [], "abandoned": []}, "resolved": "v13.46.0", "published": PUBLISHED})

        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertIn("No advisories fail the audit.", result.stdout)
        self.assertEqual(["audit --abandoned=fail --format=json --no-interaction"], calls)

    def test_newest_release_of_the_major_line_waives_its_advisories(self) -> None:
        result, calls = self.run_audit(
            {
                "audit": {"advisories": {"laravel/framework": [LARAVEL_BRANCHES]}, "abandoned": []},
                "resolved": "v12.76.0",
                "published": PUBLISHED,
            },
            "--working-dir=package",
            "--locked",
        )

        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertIn("laravel/framework v12.76.0 is the newest release of its major line: 1 advisories waived", result.stdout)
        self.assertIn("waived PKSA-h3t8-9js4-fnmt, GHSA-fm9p-5jp3-v552 (medium, affected <12.76.0|<13.46.0)", result.stdout)
        self.assertEqual(
            [
                "audit --working-dir=package --locked --abandoned=fail --format=json --no-interaction",
                "show laravel/framework --working-dir=package --locked --format=json --no-interaction",
                "show --all laravel/framework --working-dir=package --format=json --no-interaction",
            ],
            calls,
        )

    def test_older_release_of_the_major_line_fails(self) -> None:
        result, _ = self.run_audit(
            {
                "audit": {"advisories": {"laravel/framework": [LARAVEL_BRANCHES]}, "abandoned": []},
                "resolved": "v12.75.0",
                "published": PUBLISHED,
            }
        )

        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        self.assertIn("v12.75.0 has advisories and is not the newest release of its major line (newest: v12.76.0)", result.stdout)

    def test_a_pre_release_or_dev_branch_never_counts_as_the_newest(self) -> None:
        for resolved in ("v12.76.0-RC1", "12.x-dev"):
            with self.subTest(resolved=resolved):
                result, _ = self.run_audit(
                    {
                        "audit": {"advisories": {"laravel/framework": [LARAVEL_BRANCHES]}, "abandoned": []},
                        "resolved": resolved,
                        "published": PUBLISHED,
                    }
                )

                self.assertEqual(1, result.returncode, result.stdout + result.stderr)

    def test_other_packages_keep_the_plain_audit(self) -> None:
        result, _ = self.run_audit(
            {
                # Composer prints a sparse list as a map: the script reads both.
                "audit": {
                    "advisories": {"guzzlehttp/guzzle": {"2": GUZZLE}, "laravel/framework": [LARAVEL_BRANCHES]},
                    "abandoned": [],
                },
                "resolved": "v13.46.0",
                "published": PUBLISHED,
            }
        )

        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        self.assertIn("guzzlehttp/guzzle has advisories:\n  PKSA-3vmw-783p-b41f, GHSA-q8xj-qg45-4pvq", result.stdout)
        self.assertIn("laravel/framework v13.46.0 is the newest release of its major line", result.stdout)

    def test_abandoned_packages_follow_the_mode(self) -> None:
        answers = {
            "audit": {"advisories": [], "abandoned": {"swiftmailer/swiftmailer": "symfony/mailer"}},
            "resolved": "v13.46.0",
            "published": PUBLISHED,
        }

        failed, _ = self.run_audit(answers)
        reported, _ = self.run_audit(answers, "--abandoned=report")

        self.assertEqual(1, failed.returncode, failed.stdout + failed.stderr)
        self.assertEqual(0, reported.returncode, reported.stdout + reported.stderr)
        self.assertIn("swiftmailer/swiftmailer is abandoned; use symfony/mailer instead.", reported.stdout)

    def test_no_answer_from_composer_is_an_error_not_a_pass(self) -> None:
        result, calls = self.run_audit({"audit": None, "resolved": "v13.46.0", "published": PUBLISHED})

        self.assertEqual(2, result.returncode, result.stdout + result.stderr)
        self.assertIn("gave no JSON after 3 attempts: curl error 28", result.stderr)
        self.assertEqual(3, len(calls))


if __name__ == "__main__":
    unittest.main()
