"""The Android runtime bundle carries the runtimes of the catalog and nothing else.

scripts/package-android-runtime.sh used to archive the whole runtime/android
directory, so a runtime left there (8.5.8-r1, committed by mistake, replaced
by a security release) shipped in every pam-android-runtime.tar.gz and onto
the disk of every app that installed it.

Each runtime also carries THIRD-PARTY-NOTICES (card #534): every app links
libphp.a, so the app's notices take PHP's license texts from it.
"""

import json
import shutil
import subprocess
import tarfile
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SCRIPT = ROOT / "scripts/package-android-runtime.sh"
ABIS = ("arm64-v8a", "armeabi-v7a", "x86", "x86_64")


class AndroidRuntimeBundleTest(unittest.TestCase):
    def setUp(self) -> None:
        self.work = Path(tempfile.mkdtemp(prefix="pam-android-bundle-"))
        self.addCleanup(shutil.rmtree, self.work)
        self.repository = self.work / "pam"
        (self.repository / "scripts").mkdir(parents=True)
        shutil.copy2(SCRIPT, self.repository / "scripts" / SCRIPT.name)
        self.native = self.work / "pam-native"
        (self.native / "engine/src").mkdir(parents=True)

    def runtime(self, runtime_id: str, without: str | None = None) -> None:
        for abi in ABIS:
            root = self.repository / "runtime/android" / runtime_id / abi
            for relative in ("runtime.json", "lib/libphp.a", "include/php/main/php.h", "include/php/sapi/embed/php_embed.h", "THIRD-PARTY-NOTICES"):
                if f"{abi}/{relative}" == without:
                    continue
                path = root / relative
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text(f"{runtime_id} {abi}\n")

    def catalog(self, *runtime_ids: str) -> None:
        releases = {runtime_id: {"php": runtime_id.split("-")[0]} for runtime_id in runtime_ids}
        (self.repository / "runtime/catalog.json").write_text(json.dumps({"releases": releases}))

    def package(self) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            ["bash", str(self.repository / "scripts" / SCRIPT.name), str(self.native), str(self.work / "dist")],
            capture_output=True,
            text=True,
            check=False,
        )

    def test_only_the_runtimes_of_the_catalog_are_bundled(self) -> None:
        self.runtime("8.5.13-r1")
        self.runtime("8.4.28-r1")
        self.runtime("8.5.8-r1")  # left in the workspace, not in the catalog
        self.catalog("8.5.13-r1", "8.4.28-r1")

        result = self.package()
        self.assertEqual(result.returncode, 0, result.stderr)
        with tarfile.open(self.work / "dist/pam-android-runtime.tar.gz") as archive:
            names = archive.getnames()
        runtimes = sorted({name.split("/")[2] for name in names if name.startswith("runtime/android/") and name.count("/") >= 2})
        self.assertEqual(runtimes, ["8.4.28-r1", "8.5.13-r1"])
        self.assertIn("runtime/catalog.json", names)
        self.assertIn("runtime/android/8.5.13-r1/x86_64/lib/libphp.a", names)
        self.assertIn("runtime/android/8.4.28-r1/arm64-v8a/THIRD-PARTY-NOTICES", names)
        checksum = (self.work / "dist/pam-android-runtime.tar.gz.sha256").read_text()
        self.assertTrue(checksum.endswith("  pam-android-runtime.tar.gz\n"), checksum)

    def test_a_catalog_runtime_missing_from_the_tree_fails(self) -> None:
        self.runtime("8.5.13-r1")
        self.catalog("8.5.13-r1", "8.4.28-r1")

        result = self.package()
        self.assertNotEqual(result.returncode, 0)
        self.assertFalse((self.work / "dist/pam-android-runtime.tar.gz").exists())

    def test_a_runtime_without_its_notices_fails(self) -> None:
        self.runtime("8.5.13-r1", without="x86/THIRD-PARTY-NOTICES")
        self.catalog("8.5.13-r1")

        result = self.package()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("8.5.13-r1 x86 has no THIRD-PARTY-NOTICES", result.stderr)
        self.assertFalse((self.work / "dist/pam-android-runtime.tar.gz").exists())

    def test_an_empty_catalog_fails(self) -> None:
        self.runtime("8.5.13-r1")
        self.catalog()

        result = self.package()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("lists no Android runtime", result.stderr)


if __name__ == "__main__":
    unittest.main()
