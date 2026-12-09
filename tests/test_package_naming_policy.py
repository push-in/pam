import json
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


class PackageNamingPolicyTest(unittest.TestCase):
    def test_http_extensions_use_the_http_product_family(self) -> None:
        catalog = json.loads(
            (ROOT / "packages/packages.json").read_text(encoding="utf-8")
        )
        packages = {package["name"]: package for package in catalog["packages"]}

        for name in ("pushinbr/pam-http-psr", "pushinbr/pam-http-testing"):
            self.assertIn(name, packages)
            suffix = name.removeprefix("pushinbr/")
            self.assertEqual(packages[name]["repository"], suffix)
            self.assertEqual(packages[name]["path"], f"packages/{suffix.removeprefix('pam-')}")

    def test_old_generic_names_are_abandoned_compatibility_packages(self) -> None:
        migrations = {
            "psr": "pushinbr/pam-http-psr",
            "testing": "pushinbr/pam-http-testing",
        }

        for directory, replacement in migrations.items():
            manifest = json.loads(
                (ROOT / "packages" / directory / "composer.json").read_text(
                    encoding="utf-8"
                )
            )
            self.assertEqual(manifest["type"], "metapackage")
            self.assertEqual(manifest["abandoned"], replacement)
            self.assertIn(replacement, manifest["require"])

    def test_new_project_template_uses_only_product_owned_names(self) -> None:
        # `pam init`/`pam new` scaffolding lives in the PHP tooling and its
        # file templates.
        scaffold = (ROOT / "c/cli/src/Init/Scaffold.php").read_text(encoding="utf-8")
        templates = [
            path.read_text(encoding="utf-8", errors="replace")
            for path in sorted((ROOT / "c/cli/templates").rglob("*"))
            if path.is_file()
        ]
        skeleton = json.loads(
            (ROOT / "packages/skeleton/composer.json").read_text(encoding="utf-8")
        )

        self.assertNotIn("'pushinbr/pam-testing'", scaffold)
        self.assertNotIn('"pushinbr/pam-testing"', scaffold)
        for template in templates:
            self.assertNotIn('"pushinbr/pam-testing"', template)
        self.assertIn("'pushinbr/pam-http-testing' => 'http-testing',", scaffold)
        self.assertIn("'pushinbr/pam-http-psr' => 'http-psr',", scaffold)
        self.assertIn("pushinbr/pam-http-testing", skeleton["require-dev"])
        self.assertIn("pushinbr/pam-http-psr", skeleton["require"])

    def test_the_repository_names_no_domain_the_project_does_not_own(self) -> None:
        # The problem types of Nimbus and the $id of the JSON Schemas pointed at
        # a .dev domain the project never registered (push-in/pam-team#66):
        # whoever registered it would control what every error response and
        # every schema validator links to. Only the changelogs keep the old
        # name, as history.
        unowned = "pam" + r"\.dev"
        found = subprocess.run(
            ["git", "grep", "-n", "-I", "-e", unowned, "--", ".", ":(exclude)*CHANGELOG.md"],
            cwd=ROOT,
            capture_output=True,
            text=True,
            check=False,
        )
        self.assertIn(found.returncode, (0, 1), found.stderr)
        self.assertEqual(found.stdout, "", "use pamphp.com or a reserved example domain (RFC 2606)")


if __name__ == "__main__":
    unittest.main()
