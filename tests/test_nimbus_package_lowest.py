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

    def package(self, constraint: str) -> None:
        directory = self.monorepo / "packages" / "fake-package"
        shutil.rmtree(directory, ignore_errors=True)
        write(
            directory / "composer.json",
            json.dumps(
                {
                    "name": "pushinbr/fake-package",
                    "require": {"pushinbr/fake-core": constraint},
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


if __name__ == "__main__":
    unittest.main()
