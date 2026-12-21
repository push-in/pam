import json
import re
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


class VisualWorkflowContractTest(unittest.TestCase):
    def test_ios_capture_is_a_fatal_validated_cli_gate(self) -> None:
        workflow = (ROOT / ".github/workflows/ios-native.yml").read_text(encoding="utf-8")
        capture = (
            '"${GITHUB_WORKSPACE}/c/build/bin/pam" ios:screenshot . '
            "\\\n              --output artifacts/screenshots/ios-simulator.png"
        )

        self.assertIn(capture, workflow)
        self.assertNotIn('simctl io "${simulator}" screenshot', workflow)
        self.assertIn(
            'test -s "${PAM_IOS_FIXTURE}/artifacts/screenshots/ios-simulator.png"',
            workflow,
        )
        self.assertIn("ios-simulator.png.sha256", workflow)
        self.assertIn(
            "${{ runner.temp }}/pam-ios-fixture/artifacts/screenshots/ios-simulator.png",
            workflow,
        )

    def test_ios_runtime_matrix_matches_the_catalog_channel(self) -> None:
        # runtime-builder/ios/build.sh names its output after the catalog
        # channel, so a stale runtime_id makes the job look for a runtime
        # directory that was never built (pam#441, 8.5.14-r1 vs -r2).
        workflow = (ROOT / ".github/workflows/ios-native.yml").read_text(encoding="utf-8")
        catalog = json.loads((ROOT / "runtime/catalog.json").read_text(encoding="utf-8"))
        entries = re.findall(
            r"^\s+php: '([0-9.]+)'\n\s+runtime_id: (\S+)$", workflow, re.MULTILINE
        )

        self.assertTrue(entries, "no php/runtime_id pair in the ios-native matrix")
        for php, runtime_id in entries:
            with self.subTest(php=php):
                self.assertEqual(catalog["channels"][php], runtime_id)

    def test_android_product_capture_is_real_pinned_and_bimodal(self) -> None:
        workflow = (ROOT / ".github/workflows/android-visual.yml").read_text(
            encoding="utf-8"
        )
        script = (ROOT / ".github/scripts/product-visual-android.sh").read_text(
            encoding="utf-8"
        )

        self.assertIn("--template product", workflow)
        dry_run = "pam composer install --no-interaction --no-progress --prefer-dist --dry-run"
        self.assertIn(dry_run, workflow)
        self.assertLess(
            workflow.index(dry_run),
            workflow.index("pam composer install --no-interaction --no-progress --prefer-dist &&"),
        )
        # The screen renders on the host before it reaches a device.
        self.assertIn("pam composer test", workflow)
        self.assertIn(
            "reactivecircus/android-emulator-runner@a421e43855164a8197daf9d8d40fe71c6996bb0d",
            workflow,
        )
        self.assertIn("api-level: 36", workflow)
        self.assertIn("profile: pixel_6", workflow)
        self.assertIn("bash .github/scripts/product-visual-android.sh", workflow)
        self.assertIn("PAM_NATIVE_UI_REF: v", workflow)
        self.assertIn("pull_request:", workflow)
        self.assertIn("record_goldens", workflow)
        # Light and dark: a capture, pixel geometry and the golden comparison.
        self.assertIn("for mode in light dark", script)
        self.assertIn("product-native-${mode}.png", script)
        self.assertIn('"${tools}/geometry.py"', script)
        self.assertIn("scripts/product-golden.py", script)
        self.assertIn("tests/golden/product/android", script)
        for mode in ("light", "dark"):
            self.assertTrue((ROOT / f"tests/golden/product/android/product-native-{mode}.png").is_file())
        self.assertIn("product-native-light.png", workflow)
        self.assertIn("product-native-dark.png", workflow)
        self.assertIn("if-no-files-found: error", workflow)
        self.assertIn("retention-days: 30", workflow)
        self.assertIn("workflow_call:", workflow)
        self.assertIn("packages/contracts/design-tokens.json", workflow)
        self.assertIn("native-packages.json", workflow)

    def test_desktop_product_capture_uses_the_released_package_and_host(self) -> None:
        workflow = (ROOT / ".github/workflows/desktop-visual.yml").read_text(
            encoding="utf-8"
        )

        # The template under test, with PAM Desktop as a user receives it (#375):
        # the package from Packagist and the host its `pam desktop run` downloads.
        self.assertIn("scripts/build-c.sh", workflow)
        self.assertIn("c/build/bin/pam init", workflow)
        self.assertIn("--template product", workflow)
        dry_run = "pam composer install --no-interaction --no-progress --prefer-dist --dry-run"
        self.assertIn(dry_run, workflow)
        self.assertLess(
            workflow.index(dry_run),
            workflow.index("pam composer install --no-interaction --no-progress --prefer-dist &&"),
        )
        self.assertIn("pam composer test", workflow)
        self.assertIn("theme-css.php --desktop | cmp - src/theme.css", workflow)
        self.assertIn("exec setsid pam desktop run --yes", workflow)
        self.assertIn("desktop-package.json", workflow)
        for retired in ("cargo", "PAM_DESKTOP_COMMIT", "repositories.pam-desktop", "pam desktop visual",
                        "WindowTheme", "--pid"):
            self.assertNotIn(retired, workflow)
        # Dark mode is the GTK setting the host follows without a portal.
        self.assertIn("GTK_USE_PORTAL=0", workflow)
        self.assertIn("gtk-application-prefer-dark-theme=1", workflow)
        self.assertIn("Xvfb", workflow)
        self.assertIn("xdotool search --onlyvisible --name '^PAM Desktop$'", workflow)
        self.assertIn("import -display", workflow)
        self.assertIn("capture_theme light", workflow)
        self.assertIn("capture_theme dark", workflow)
        self.assertIn("product-desktop-light.png", workflow)
        self.assertIn("product-desktop-dark.png", workflow)
        self.assertIn("if-no-files-found: error", workflow)
        self.assertIn("retention-days: 30", workflow)
        self.assertIn("workflow_call:", workflow)
        self.assertIn("packages/contracts/design-tokens.json", workflow)

    def test_cross_surface_workflow_requires_both_surfaces_and_both_modes(self) -> None:
        workflow = (ROOT / ".github/workflows/product-visual.yml").read_text(
            encoding="utf-8"
        )

        self.assertIn("uses: ./.github/workflows/android-visual.yml", workflow)
        self.assertIn("uses: ./.github/workflows/desktop-visual.yml", workflow)
        self.assertIn("needs: [android, desktop]", workflow)
        self.assertEqual(len(re.findall(r"actions/download-artifact@(?:v\d+\b|[0-9a-f]{40} # v\d+\.)", workflow)), 2)
        self.assertIn("cmp \\", workflow)
        self.assertEqual(workflow.count("python3 scripts/product-visual-evidence.py"), 2)
        self.assertIn("--mode-code 1", workflow)
        self.assertIn("--mode-code 2", workflow)
        self.assertIn("sha256sum --check --strict SHA256SUMS", workflow)
        self.assertIn("pam-product-visual-certified-${{ github.sha }}", workflow)
        # The record names the packages the captures ran on, not stale commit pins.
        self.assertIn("visual/android/artifacts/native-packages.json", workflow)
        self.assertIn("visual/desktop/artifacts/desktop-package.json", workflow)
        self.assertNotIn("_COMMIT", workflow)
        self.assertIn("      - c/cli/templates/product/**", workflow)
        self.assertNotIn("continue-on-error", workflow)
        self.assertIn("if-no-files-found: error", workflow)
        self.assertIn("retention-days: 30", workflow)


if __name__ == "__main__":
    unittest.main()
