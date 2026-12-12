import json
import re
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
PACKAGES = sorted(ROOT.glob("packages/nimbus-*/composer.json"))
DOCS_URL = "https://github.com/push-in/pam/blob/main/"


def section(readme: str, title: str) -> str:
    match = re.search(rf"^## {re.escape(title)}\n(.*?)(?=^## |\Z)", readme, re.M | re.S)
    return match.group(1) if match else ""


class NimbusPackageReadmesTest(unittest.TestCase):
    """The split READMEs are what contributors and Packagist visitors read."""

    def test_the_package_list_is_not_empty(self) -> None:
        self.assertGreaterEqual(len(PACKAGES), 15)

    def test_development_steps_use_the_monorepo_test_script(self) -> None:
        # A bare path repository over ../* offers the siblings as dev-main only, so
        # `^0.8` of pushinbr/nimbus cannot resolve (#162). The script gives each
        # sibling the version of its CHANGELOG, as the PHP packages workflow does.
        for manifest_path in PACKAGES:
            directory = manifest_path.parent.name
            manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
            if manifest.get("type") == "metapackage":
                continue  # nimbus-full: no code and no tests
            if not any(name.startswith("pushinbr/") for name in manifest.get("require", {})):
                continue
            with self.subTest(package=directory):
                readme = (manifest_path.parent / "README.md").read_text(encoding="utf-8")
                development = section(readme, "Development")
                self.assertIn(f"scripts/nimbus-package-test.sh {directory}\n", development)
                self.assertNotIn('"url": "../*"', readme)
                self.assertNotIn("composer config repositories", readme)

    def test_homepage_and_documentation_link_point_to_the_package_docs(self) -> None:
        for manifest_path in PACKAGES:
            directory = manifest_path.parent.name
            manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
            readme = (manifest_path.parent / "README.md").read_text(encoding="utf-8")
            with self.subTest(package=directory):
                homepage = manifest["homepage"]
                self.assertTrue(homepage.startswith(DOCS_URL), homepage)
                self.assertTrue((ROOT / homepage.removeprefix(DOCS_URL)).is_file(), homepage)
                # 14 READMEs once sent every package to the routing guide (#162).
                self.assertNotIn(
                    "pamphp.com/basics/routing", readme, "link the package's own docs, not routing"
                )
                first_link = re.search(r"^\[Documentation\]\(([^)]+)\)", readme, re.M)
                if first_link:
                    self.assertEqual(first_link.group(1), homepage)
                for target in re.findall(r"Documentation: \[[^\]]+\]\(([^)]+)\)", readme):
                    self.assertEqual(target, homepage)


if __name__ == "__main__":
    unittest.main()
