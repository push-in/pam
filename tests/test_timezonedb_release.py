import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SCRIPT = ROOT / "scripts/check-timezonedb-release.py"
FIXTURES = ROOT / "tests/fixtures/timezonedb-release"
PIN_2026_6 = (
    "timezonedb_version=2026.6\n"
    "timezonedb_commit=708cb99391c9d16990f83c1d12af9a1b5f5b7002\n"
    "timezonedb_sha256=77cd44d6cdfdb4316fc99bddd6efe625a0bbe0158d09f92c8855b7eba2d6e334\n"
)


def run(*arguments: str, github: bool = False) -> subprocess.CompletedProcess:
    environment = {key: value for key, value in os.environ.items() if key != "GITHUB_ACTIONS"}
    if github:
        environment["GITHUB_ACTIONS"] = "true"
    return subprocess.run(
        [sys.executable, str(SCRIPT), *arguments],
        capture_output=True,
        text=True,
        timeout=60,
        check=False,
        env=environment,
    )


class TimezonedbReleaseTest(unittest.TestCase):
    def deps_script(self, text: str) -> str:
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        path = Path(directory.name) / "install-c-build-deps.sh"
        path.write_text(text, encoding="utf-8")
        return str(path)

    def test_the_repository_pin_is_the_latest_tag_of_the_fixture(self) -> None:
        result = run("--tags-file", str(FIXTURES / "tags-current.txt"))

        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(
            result.stdout,
            "timezonedb 2026.6 (708cb99391c9d16990f83c1d12af9a1b5f5b7002) is the latest release\n",
        )

    def test_the_repository_pin_downloads_from_github_and_not_from_pecl(self) -> None:
        text = (ROOT / ".github/scripts/install-c-build-deps.sh").read_text(encoding="utf-8")

        self.assertIn("https://codeload.github.com/php/pecl-datetime-timezonedb/tar.gz/${timezonedb_commit}", text)
        for path in (ROOT / ".github").rglob("*"):
            if path.is_file():
                self.assertNotIn("pecl.php.net", path.read_text(encoding="utf-8", errors="replace"), path)

    def test_a_newer_tag_fails_with_the_latest_release_by_number(self) -> None:
        result = run("--deps-script", self.deps_script(PIN_2026_6), "--tags-file", str(FIXTURES / "tags-newer.txt"))

        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertEqual(
            result.stdout,
            "timezonedb 2026.6 is behind: https://github.com/php/pecl-datetime-timezonedb has 2026.10 "
            "(commit 3333333333333333333333333333333333333333)\n",
        )

    def test_warn_only_reports_a_newer_tag_as_a_warning_and_passes(self) -> None:
        script = self.deps_script("# pinned\n" + PIN_2026_6)

        result = run("--deps-script", script, "--tags-file", str(FIXTURES / "tags-newer.txt"), "--warn-only", github=True)

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("timezonedb 2026.6 is behind:", result.stdout)
        self.assertRegex(
            result.stdout,
            r"(?m)^::warning file=\S*install-c-build-deps\.sh,line=2,title=timezonedb pin::timezonedb 2026\.6 is behind: ",
        )
        self.assertNotIn("::error", result.stdout)

    def test_a_newer_tag_is_an_error_annotation_without_warn_only(self) -> None:
        result = run(
            "--deps-script", self.deps_script(PIN_2026_6),
            "--tags-file", str(FIXTURES / "tags-newer.txt"),
            github=True,
        )

        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertRegex(result.stdout, r"(?m)^::error file=\S*install-c-build-deps\.sh,line=1,title=timezonedb pin::")

    def test_warn_only_still_fails_on_a_commit_that_is_not_the_tag_commit(self) -> None:
        pin = PIN_2026_6.replace("708cb99391c9d16990f83c1d12af9a1b5f5b7002", "0648890a2e0965a7a48c1648547eca1a89e0edfe")

        result = run(
            "--deps-script", self.deps_script(pin),
            "--tags-file", str(FIXTURES / "tags-current.txt"),
            "--warn-only",
            github=True,
        )

        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertRegex(result.stdout, r"(?m)^::error file=\S*install-c-build-deps\.sh,line=2,title=timezonedb pin::timezonedb_commit=")

    def test_a_current_pin_has_no_annotation(self) -> None:
        result = run("--tags-file", str(FIXTURES / "tags-current.txt"), github=True)

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertNotIn("::", result.stdout)

    def test_the_x86_64_release_build_runs_the_check_and_ci_runs_this_test(self) -> None:
        workflow = (ROOT / ".github/workflows/release-build.yml").read_text(encoding="utf-8")
        linux = workflow[: workflow.index("\n  build-macos:\n")]
        step = linux.index("      - name: Check the timezonedb pin\n")
        # git comes from the job's first step; the check runs before the long build.
        self.assertLess(linux.index("ca-certificates curl git "), step)
        self.assertLess(step, linux.index("      - name: Install the C toolchain and the PHP Embed SDK\n"))
        body = linux[step: linux.index("      - name:", step + 1)]
        self.assertIn("        if: matrix.variant == 'pgo'\n", body)
        self.assertIn("          PAM_RELEASE: ${{ inputs.release }}\n", body)
        # A tag fails on a newer release; a pull request only gets the warning.
        self.assertIn(
            '          if test "${PAM_RELEASE}" = true; then\n'
            "            python3 scripts/check-timezonedb-release.py\n"
            "          else\n"
            "            python3 scripts/check-timezonedb-release.py --warn-only\n"
            "          fi\n",
            body,
        )
        self.assertIn("tests.test_timezonedb_release", (ROOT / ".github/workflows/ci.yml").read_text(encoding="utf-8"))

    def test_the_markdown_report_says_how_to_update(self) -> None:
        result = run(
            "--deps-script", self.deps_script(PIN_2026_6),
            "--tags-file", str(FIXTURES / "tags-newer.txt"),
            "--markdown",
        )

        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertIn("- timezonedb 2026.6 is behind:", result.stdout)
        self.assertIn("tar.gz/3333333333333333333333333333333333333333", result.stdout)

    def test_the_markdown_report_of_a_current_pin(self) -> None:
        result = run(
            "--deps-script", self.deps_script(PIN_2026_6),
            "--tags-file", str(FIXTURES / "tags-current.txt"),
            "--markdown",
        )

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout, "The pinned timezonedb 2026.6 is the latest release.\n")

    def test_a_commit_that_is_not_the_tag_commit_fails(self) -> None:
        # 0648890a… is the annotated tag object of 2026.6, not the commit it points to.
        pin = PIN_2026_6.replace("708cb99391c9d16990f83c1d12af9a1b5f5b7002", "0648890a2e0965a7a48c1648547eca1a89e0edfe")

        result = run("--deps-script", self.deps_script(pin), "--tags-file", str(FIXTURES / "tags-current.txt"))

        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertEqual(
            result.stdout,
            "timezonedb_commit=0648890a2e0965a7a48c1648547eca1a89e0edfe is not the commit of tag 2026.6 "
            "(708cb99391c9d16990f83c1d12af9a1b5f5b7002)\n",
        )

    def test_a_version_without_a_tag_fails(self) -> None:
        pin = PIN_2026_6.replace("version=2026.6", "version=2026.2")

        result = run("--deps-script", self.deps_script(pin), "--tags-file", str(FIXTURES / "tags-current.txt"))

        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertIn("timezonedb 2026.2 has no release tag", result.stdout)
        self.assertIn("timezonedb 2026.2 is behind", result.stdout)

    def test_a_script_without_the_pin_lines_cannot_be_checked(self) -> None:
        result = run("--deps-script", self.deps_script("curl https://example.invalid/timezonedb.tgz\n"),
                     "--tags-file", str(FIXTURES / "tags-current.txt"))

        self.assertEqual(result.returncode, 2)
        self.assertEqual(result.stdout, "")
        self.assertIn("has no timezonedb_commit, timezonedb_sha256, timezonedb_version line", result.stderr)

    def test_a_malformed_pin_cannot_be_checked(self) -> None:
        for pin, message in (
            (PIN_2026_6.replace("version=2026.6", "version=latest"), "is not a YEAR.N release"),
            (PIN_2026_6.replace("commit=708cb993", "commit=708cb99"), "is not a full commit hash"),
            (PIN_2026_6 + "timezonedb_version=2026.7\n", "sets timezonedb_version twice"),
        ):
            with self.subTest(message=message):
                result = run("--deps-script", self.deps_script(pin), "--tags-file", str(FIXTURES / "tags-current.txt"))

                self.assertEqual(result.returncode, 2)
                self.assertIn(message, result.stderr)

    def test_a_listing_without_release_tags_cannot_be_checked(self) -> None:
        listing = self.deps_script("840319ae3919e306321d06a2adfb41c7604acedc\trefs/tags/RELEASE_2023_4^{}\n")

        result = run("--deps-script", self.deps_script(PIN_2026_6), "--tags-file", listing)

        self.assertEqual(result.returncode, 2)
        self.assertIn("lists no YEAR.N release tag", result.stderr)


if __name__ == "__main__":
    unittest.main()
