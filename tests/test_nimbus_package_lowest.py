""".github/php-packages/nimbus-package-lowest.sh against a local Composer repository (no network).

A fake core is published as pushinbr/fake-core 1.0.0 and 1.1.0; only 1.1.0 has the
interface the fake package implements. The script must fail when the package's
constraint still accepts 1.0.0, pass when it starts at 1.1.0, pass with a notice when
the floor is not published yet, and fail when a published floor does not resolve.
"""

from __future__ import annotations

import json
import os
import pathlib
import shutil
import subprocess
import tempfile
import unittest
import zipfile

ROOT = pathlib.Path(__file__).resolve().parents[1]
SCRIPT = ROOT / ".github" / "php-packages" / "nimbus-package-lowest.sh"


def write(path: pathlib.Path, text: str) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(text)


@unittest.skipUnless(shutil.which("composer") and shutil.which("php"), "needs composer and php")
class NimbusPackageLowestTest(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = pathlib.Path(tempfile.mkdtemp(prefix="nimbus-lowest-"))
        self.addCleanup(shutil.rmtree, self.tmp, True)
        self.repository = self.tmp / "composer-repository"
        self.repository.mkdir()
        self.publish_core()
        # A repository copy with only what the script needs.
        self.monorepo = self.tmp / "monorepo"
        self.script = self.monorepo / ".github" / "php-packages" / SCRIPT.name
        self.script.parent.mkdir(parents=True)
        shutil.copy(SCRIPT, self.script)

    def publish_core(self, php: str = ">=8.1") -> None:
        versions = {}
        for version, has_interface in (("1.0.0", False), ("1.1.0", True)):
            archive = self.repository / f"fake-core-{version}.zip"
            manifest = {
                "name": "pushinbr/fake-core",
                "version": version,
                "require": {"php": php},
                "autoload": {"psr-4": {"Fake\\Core\\": "src/"}},
            }
            with zipfile.ZipFile(archive, "w") as zipped:
                zipped.writestr("composer.json", json.dumps(manifest))
                zipped.writestr("src/Core.php", "<?php\nnamespace Fake\\Core;\nfinal class Core {}\n")
                if has_interface:
                    zipped.writestr(
                        "src/Inspectable.php",
                        "<?php\nnamespace Fake\\Core;\ninterface Inspectable {}\n",
                    )
            versions[version] = manifest | {"dist": {"type": "zip", "url": str(archive)}}
        write(
            self.repository / "packages.json",
            json.dumps({"packages": {"pushinbr/fake-core": versions}}),
        )

    def publish_core_with_a_library(self) -> None:
        """fake-core 1.0.0 needs vendor/lib ^1, 1.1.0 needs ^2; both lib majors are published."""
        packages: dict[str, dict[str, object]] = {"pushinbr/fake-core": {}, "vendor/lib": {}}
        for version in ("1.0.0", "2.0.0"):
            archive = self.repository / f"lib-{version}.zip"
            manifest = {"name": "vendor/lib", "version": version, "autoload": {"psr-4": {"Vendor\\Lib\\": "src/"}}}
            with zipfile.ZipFile(archive, "w") as zipped:
                zipped.writestr("composer.json", json.dumps(manifest))
                zipped.writestr("src/Lib.php", "<?php\nnamespace Vendor\\Lib;\nfinal class Lib {}\n")
            packages["vendor/lib"][version] = manifest | {"dist": {"type": "zip", "url": str(archive)}}
        for version, lib, has_interface in (("1.0.0", "^1.0", False), ("1.1.0", "^2.0", True)):
            archive = self.repository / f"fake-core-lib-{version}.zip"
            manifest = {
                "name": "pushinbr/fake-core",
                "version": version,
                "require": {"vendor/lib": lib},
                "autoload": {"psr-4": {"Fake\\Core\\": "src/"}},
            }
            with zipfile.ZipFile(archive, "w") as zipped:
                zipped.writestr("composer.json", json.dumps(manifest))
                if has_interface:
                    zipped.writestr("src/Inspectable.php", "<?php\nnamespace Fake\\Core;\ninterface Inspectable {}\n")
            packages["pushinbr/fake-core"][version] = manifest | {"dist": {"type": "zip", "url": str(archive)}}
        write(self.repository / "packages.json", json.dumps({"packages": packages}))

    def package(self, constraint: str, *, extra: dict[str, str] | None = None, dev: bool = False) -> None:
        directory = self.monorepo / "packages" / "fake-package"
        shutil.rmtree(directory, ignore_errors=True)
        write(
            directory / "composer.json",
            json.dumps(
                {
                    "name": "pushinbr/fake-package",
                    "require": ({} if dev else {"pushinbr/fake-core": constraint}) | (extra or {}),
                    **({"require-dev": {"pushinbr/fake-core": constraint}} if dev else {}),
                    "autoload": {"psr-4": {"Fake\\Package\\": "src/"}},
                    "scripts": {"test": "php tests/check.php"},
                }
            ),
        )
        write(
            directory / "src" / "Queue.php",
            "<?php\nnamespace Fake\\Package;\n"
            "final class Queue implements \\Fake\\Core\\Inspectable {}\n",
        )
        write(
            directory / "tests" / "check.php",
            "<?php\nrequire __DIR__ . '/../vendor/autoload.php';\n"
            "new Fake\\Package\\Queue();\necho \"package works\\n\";\n",
        )

    def run_script(self, *, github: bool = False) -> subprocess.CompletedProcess[str]:
        environment = dict(os.environ)
        environment.pop("GITHUB_ACTIONS", None)
        environment.update(
            {
                "NIMBUS_LOWEST_REPOSITORY": str(self.repository),
                "COMPOSER_HOME": str(self.tmp / "composer-home"),
                "COMPOSER_CACHE_DIR": str(self.tmp / "composer-cache"),
                "COMPOSER_NO_AUDIT": "1",
                "COMPOSER_DISABLE_NETWORK": "1",
            }
        )
        if github:
            environment["GITHUB_ACTIONS"] = "true"
        return subprocess.run(
            ["bash", str(self.script), "fake-package"],
            capture_output=True,
            text=True,
            env=environment,
            timeout=300,
            check=False,
        )

    def test_a_constraint_that_accepts_a_core_without_the_api_fails(self) -> None:
        self.package("^1.0")
        result = self.run_script()
        output = result.stdout + result.stderr
        self.assertNotEqual(0, result.returncode, output)
        self.assertIn("pushinbr/fake-core 1.0.0", output)
        self.assertIn('Interface "Fake\\Core\\Inspectable" not found', output)
        # The working copy keeps no vendor/ or lock from the run.
        directory = self.monorepo / "packages" / "fake-package"
        self.assertFalse((directory / "vendor").exists())
        self.assertFalse((directory / "composer.lock").exists())

    def test_a_constraint_that_starts_at_the_api_passes(self) -> None:
        self.package("^1.1")
        result = self.run_script()
        output = result.stdout + result.stderr
        self.assertEqual(0, result.returncode, output)
        self.assertIn("pushinbr/fake-core 1.1.0", output)
        self.assertIn("package works", output)

    def test_an_unpublished_floor_passes_with_a_notice(self) -> None:
        self.package("^1.2")
        result = self.run_script(github=True)
        output = result.stdout + result.stderr
        self.assertEqual(0, result.returncode, output)
        self.assertIn(
            "::notice title=fake-package lowest::not resolvable yet: "
            "pushinbr/fake-core ^1.2 (floor 1.2.0) is not published",
            result.stdout,
        )
        self.assertNotIn("package works", output)

    def test_a_published_floor_that_does_not_resolve_fails(self) -> None:
        self.publish_core(php=">=99")
        self.package("^1.0")
        result = self.run_script()
        output = result.stdout + result.stderr
        self.assertEqual(1, result.returncode, output)
        self.assertIn("do not resolve", output)
        self.assertNotIn("notice", output)

    def test_a_floor_kept_out_by_a_locked_library_fails(self) -> None:
        # The first update locks vendor/lib 2.0.0 (with fake-core 1.1.0); without -W the
        # lowest pass cannot take fake-core 1.0.0, which needs vendor/lib ^1, and used to
        # pass on 1.1.0 without testing the floor (QA of push-in/pam-team#1062).
        self.publish_core_with_a_library()
        self.package("^1.0", extra={"vendor/lib": "^1.0 || ^2.0"})
        result = self.run_script()
        output = result.stdout + result.stderr
        self.assertEqual(1, result.returncode, output)
        self.assertIn(
            "pushinbr/fake-core resolved to 1.1.0, above 1.0.0, the lowest published version of ^1.0.",
            output,
        )
        self.assertIn("vendor/lib", output)  # Composer's why-not names the blocker
        self.assertNotIn("package works", output)

    def test_a_floor_no_sibling_accepts_only_gets_a_notice(self) -> None:
        # fake-addon needs fake-core ^1.1, so fake-core 1.0.0 is never installable next to
        # it: there is no untested floor, and the package passes on 1.1.0.
        self.publish_core()
        packages = json.loads((self.repository / "packages.json").read_text())["packages"]
        archive = self.repository / "fake-addon-1.0.0.zip"
        manifest = {"name": "pushinbr/fake-addon", "version": "1.0.0", "require": {"pushinbr/fake-core": "^1.1"}}
        with zipfile.ZipFile(archive, "w") as zipped:
            zipped.writestr("composer.json", json.dumps(manifest))
        packages["pushinbr/fake-addon"] = {"1.0.0": manifest | {"dist": {"type": "zip", "url": str(archive)}}}
        write(self.repository / "packages.json", json.dumps({"packages": packages}))
        self.package("^1.0", extra={"pushinbr/fake-addon": "^1.0"})
        result = self.run_script(github=True)
        output = result.stdout + result.stderr
        self.assertEqual(0, result.returncode, output)
        self.assertIn(
            "::notice title=fake-package lowest::pushinbr/fake-core 1.0.0 cannot be installed with the"
            " other requirements; tested 1.1.0.",
            result.stdout,
        )
        self.assertIn("package works", output)

    def test_a_dev_requirement_above_its_floor_only_gets_a_warning(self) -> None:
        self.publish_core_with_a_library()
        self.package("^1.0", extra={"vendor/lib": "^1.0 || ^2.0"}, dev=True)
        result = self.run_script(github=True)
        output = result.stdout + result.stderr
        self.assertEqual(0, result.returncode, output)
        self.assertIn(
            "::warning title=fake-package lowest::dev requirement pushinbr/fake-core resolved to 1.1.0,"
            " above its floor 1.0.0 (^1.0).",
            result.stdout,
        )
        self.assertIn("package works", output)


if __name__ == "__main__":
    unittest.main()
