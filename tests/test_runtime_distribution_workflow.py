import hashlib
import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


class RuntimeDistributionWorkflowTest(unittest.TestCase):
    def test_runtime_launchers_expose_the_canonical_package_home(self) -> None:
        linux = (ROOT / "scripts/package-runtime.sh").read_text(encoding="utf-8")
        macos = (ROOT / "scripts/package-runtime-macos.sh").read_text(encoding="utf-8")

        self.assertIn('export PAM_HOME="$PAM_INSTALL_ROOT/share/pam"', linux)
        self.assertIn('export PATH="$PAM_INSTALL_ROOT/bin:$PATH"', linux)
        self.assertIn('cp "${package_root}/bin/pam-run" "${package_root}/bin/php"', linux)
        bundle = (ROOT / "scripts/build-php-bundle.sh").read_text(encoding="utf-8")
        self.assertIn("modules='timezonedb opcache ", bundle)
        self.assertIn('export PAM_HOME="${pam_install_root}/share/pam"', macos)
        self.assertIn('export PATH="${pam_install_root}/bin:${PATH}"', macos)
        self.assertIn('cp "${package_root}/bin/pam-run" "${package_root}/bin/php"', macos)

        workflow = (ROOT / ".github/workflows/ci.yml").read_text(encoding="utf-8")
        self.assertIn("composer_child_version", workflow)
        self.assertIn('test "${composer_child_version}" = "${embedded_version}"', workflow)

    def test_clean_host_workflow_is_signed_bounded_and_fail_closed(self) -> None:
        workflow = (ROOT / ".github/workflows/runtime-distribution.yml").read_text(
            encoding="utf-8"
        )

        self.assertIn("workflow_call:", workflow)
        self.assertIn("evidence_key:", workflow)
        self.assertIn("evidence_key_identity:", workflow)
        self.assertIn("required: true", workflow)
        self.assertIn("target: linux-x86_64", workflow)
        self.assertIn("target: linux-aarch64", workflow)
        self.assertIn("runner: ubuntu-24.04-arm", workflow)
        self.assertIn("target: macos-x86_64", workflow)
        self.assertIn("target: macos-arm64", workflow)
        self.assertIn("runner: macos-15-intel", workflow)
        self.assertIn("runner: macos-15", workflow)
        self.assertIn("architecture_code: 1", workflow)
        self.assertIn("architecture_code: 2", workflow)
        self.assertIn("name: pam-${{ matrix.target }}", workflow)
        self.assertIn("gh release download", workflow)
        self.assertEqual(workflow.count("gh attestation verify"), 4)
        self.assertEqual(workflow.count("--signer-workflow"), 4)
        self.assertEqual(workflow.count("--source-digest"), 4)
        self.assertEqual(workflow.count("--deny-self-hosted-runners"), 4)
        self.assertEqual(workflow.count("gh attestation download"), 4)
        self.assertIn("gh attestation trusted-root", workflow)
        self.assertIn("candidate-verification.json", workflow)
        self.assertIn("baseline-verification.json", workflow)
        self.assertEqual(
            workflow.count(
                'tagged_revision=$(git rev-parse "refs/tags/${PAM_CURRENT_TAG}^{commit}")'
            ),
            2,
        )
        self.assertEqual(
            workflow.count('test "${current_revision}" = "${tagged_revision}"'),
            2,
        )
        self.assertEqual(
            workflow.count(
                "printf 'PAM_CURRENT_TAG=%s\\n' \"${PAM_CURRENT_TAG}\""
            ),
            2,
        )
        self.assertEqual(
            workflow.count(
                "printf 'PAM_CURRENT_SOURCE_REF=refs/tags/%s\\n' \"${PAM_CURRENT_TAG}\""
            ),
            2,
        )
        self.assertEqual(
            workflow.count('--source-ref "${PAM_CURRENT_SOURCE_REF}"'), 2
        )
        self.assertNotIn(
            'test "${GITHUB_REF}" = "refs/tags/${PAM_CURRENT_TAG}"', workflow
        )
        self.assertNotIn('test "${current_revision}" = "${GITHUB_SHA}"', workflow)
        self.assertIn('--pattern "pam-${baseline_tag}-${{ matrix.target }}.tar.gz"', workflow)
        self.assertEqual(
            workflow.count("python3 scripts/select-release-baseline.py"), 2
        )
        self.assertNotIn("sort -V", workflow)
        self.assertIn("--network none", workflow)
        self.assertIn("docker image inspect", workflow)
        self.assertIn("baselineArtifact:", workflow)
        self.assertIn("git rev-parse HEAD", workflow)
        self.assertIn("distribution:sign", workflow)
        self.assertIn("distribution:verify", workflow)
        self.assertEqual(workflow.count('--arg releaseVersion "${PAM_CURRENT_TAG}"'), 2)
        self.assertEqual(workflow.count("releaseVersion: $releaseVersion"), 2)
        self.assertEqual(workflow.count("issued_at_unix=$(date +%s)"), 2)
        self.assertEqual(
            workflow.count("expires_at_unix=$((issued_at_unix + 2678400))"), 2
        )
        self.assertEqual(workflow.count("issuedAtUnix: $issuedAtUnix"), 2)
        self.assertEqual(workflow.count("expiresAtUnix: $expiresAtUnix"), 2)
        self.assertIn("shred -u", workflow)
        self.assertIn(".signingIdentitySha256", workflow)
        self.assertNotIn("continue-on-error", workflow)
        self.assertIn("if-no-files-found: error", workflow)
        self.assertIn("retention-days: 30", workflow)
        self.assertIn("certification-runtime-distribution-${{ matrix.target }}", workflow)
        self.assertIn('test "${machine}" = "${PAM_EXPECTED_MACHINE}"', workflow)
        self.assertIn('test -n "${ImageVersion:-}"', workflow)
        self.assertIn("platformCode: 2", workflow)
        self.assertIn("mv -fh clean-host/install/next", workflow)
        self.assertEqual(
            workflow.count("get_loaded_extensions()"),
            2,
        )
        self.assertIn(
            '"\\$modules = get_loaded_extensions(); sort(\\$modules, SORT_STRING); '
            'echo implode(PHP_EOL, \\$modules), PHP_EOL;"',
            workflow,
        )
        self.assertEqual(workflow.count("module-load.stderr"), 6)
        self.assertIn(
            'test "$(wc -l <clean-host/module-load.stderr)" -le 1', workflow
        )
        self.assertIn('grep -Fx "${timezone_warning}" clean-host/module-load.stderr', workflow)
        self.assertEqual(workflow.count("runtime-loaded-modules.txt"), 6)
        self.assertEqual(
            workflow.count('grep -Fx "timezonedb" clean-host/loaded-modules.txt'),
            1,
        )
        self.assertEqual(
            workflow.count('test "$(wc -c <clean-host/loaded-modules.unsorted)" -le 1048576'),
            2,
        )

        release = (ROOT / ".github/workflows/release-build.yml").read_text(encoding="utf-8")
        self.assertIn(".github/scripts/install-c-build-deps.sh", release)
        toolchain = (ROOT / ".github/scripts/install-c-build-deps.sh").read_text(encoding="utf-8")
        self.assertIn("timezonedb-2026.6.tgz", toolchain)
        self.assertIn(
            "17241d407602c04083b27d469b9c3362558bdac5e62b5940ac3dfdc430686d00",
            toolchain,
        )
        self.assertIn('"phpize${php}"', toolchain)
        self.assertIn("php=${PHP_SERIES:-8.5}", toolchain)
        # The static build keeps PHP's own timezone database, which is newer
        # than a pinned PECL timezonedb (ADR 0014); only the shared aarch64
        # bundle builds the extension.
        static_php = (ROOT / "c/tools/build-static-php.sh").read_text(encoding="utf-8")
        self.assertNotIn("--enable-timezonedb", static_php)
        self.assertNotIn("TIMEZONEDB_VERSION", static_php)

    def test_release_cannot_publish_before_distribution_certification(self) -> None:
        # release.yml builds every target through the reusable release-build.yml.
        workflow = "".join(
            (ROOT / ".github/workflows" / name).read_text(encoding="utf-8")
            for name in ("release.yml", "release-build.yml")
        )

        self.assertIn("uses: ./.github/workflows/runtime-distribution.yml", workflow)
        self.assertIn("release-preflight:", workflow)
        self.assertIn("Validate release authority before expensive builds", workflow)
        self.assertEqual(workflow.count("needs: release-preflight"), 3)
        # Every target is built by the reusable release-build.yml and attested
        # here, so the attestations name release.yml as their signer workflow.
        self.assertIn("uses: ./.github/workflows/release-build.yml", workflow)
        self.assertIn("needs: [build, attest]", workflow)
        self.assertNotIn("actions/attest", (ROOT / ".github/workflows/release-build.yml").read_text(encoding="utf-8"))
        self.assertIn('test -n "${PAM_EVIDENCE_KEY}"', workflow)
        self.assertIn(
            'tagged_revision=$(git rev-parse "refs/tags/${PAM_RELEASE_TAG}^{commit}")',
            workflow,
        )
        self.assertIn(
            "evidence_key: ${{ secrets.PAM_DISTRIBUTION_EVIDENCE_KEY }}", workflow
        )
        self.assertIn("vars.PAM_DISTRIBUTION_EVIDENCE_KEY_SHA256", workflow)
        self.assertIn("certify-runtime-distribution", workflow)
        self.assertIn("community-first-run", workflow)
        self.assertIn("docs/schemas/distribution-evidence.schema.json", workflow)
        self.assertIn("Package the signed clean-host certification", workflow)
        self.assertIn(
            "for target in linux-x86_64 linux-aarch64 macos-x86_64 macos-arm64",
            workflow,
        )
        self.assertIn("runtime-distribution-${target}.tar.gz", workflow)
        self.assertIn("PAM_UPDATE_SIGNING_IDENTITY_SHA256", workflow)
        self.assertIn("PAM_UPDATE_NEXT_SIGNING_IDENTITY_SHA256", workflow)
        self.assertIn("PAM_DISTRIBUTION_NEXT_EVIDENCE_KEY_SHA256", workflow)
        self.assertIn("pam-${PAM_RELEASE_TAG}-${target}.update.json", workflow)
        self.assertEqual(workflow.count("grep -Eq '^[0-9a-f]{64}$'"), 6)
        self.assertEqual(
            workflow.count(
                'test "${PAM_UPDATE_NEXT_SIGNING_IDENTITY_SHA256}" != "${PAM_UPDATE_SIGNING_IDENTITY_SHA256}"'
            ),
            2,
        )
        self.assertEqual(
            workflow.count("certification-runtime-distribution-linux-"), 2
        )
        self.assertEqual(
            workflow.count("certification-runtime-distribution-macos-"), 2
        )


@unittest.skipUnless(shutil.which("dpkg-query"), "dpkg-query is not installed")
class BundleProvenanceTest(unittest.TestCase):
    """scripts/check-dpkg-provenance.sh against a dpkg database of its own (#354):
    the PHP bundle takes only unchanged files of installed packages."""

    def setUp(self) -> None:
        self.directory = Path(tempfile.mkdtemp(prefix="pam-provenance-"))
        self.addCleanup(shutil.rmtree, self.directory)
        self.lib = self.directory / "usr/lib/triplet"
        self.lib.mkdir(parents=True)
        self.admindir = self.directory / "dpkg"
        (self.admindir / "info").mkdir(parents=True)
        (self.admindir / "updates").mkdir()
        # The multiarch layout of current dpkg: info/<package>:<arch>.list
        (self.admindir / "info/format").write_text("1\n", encoding="utf-8")
        packaged = self.lib / "libpackaged.so.1.0"
        packaged.write_bytes(b"\x7fELF packaged library")
        (self.lib / "libpackaged.so.1").symlink_to("libpackaged.so.1.0")
        files = [packaged, self.lib / "libpackaged.so.1"]
        (self.admindir / "status").write_text(
            "Package: libpackaged1\nStatus: install ok installed\nPriority: optional\n"
            "Section: libs\nMaintainer: PAM <pam@example.test>\nArchitecture: amd64\n"
            "Multi-Arch: same\nVersion: 1.0\nDescription: test library\n\n",
            encoding="utf-8",
        )
        (self.admindir / "info/libpackaged1:amd64.list").write_text(
            "".join("%s\n" % path for path in files), encoding="utf-8"
        )
        (self.admindir / "info/libpackaged1:amd64.md5sums").write_text(
            "%s  %s\n" % (hashlib.md5(packaged.read_bytes()).hexdigest(), str(packaged).lstrip("/")),
            encoding="utf-8",
        )

    def check(self, *paths: Path) -> subprocess.CompletedProcess:
        return subprocess.run(
            [str(ROOT / "scripts/check-dpkg-provenance.sh"), *map(str, paths)],
            env={**os.environ, "DPKG_ADMINDIR": str(self.admindir)},
            capture_output=True,
            text=True,
            check=False,
        )

    def test_an_unchanged_packaged_file_and_its_symlink_pass(self) -> None:
        result = self.check(self.lib / "libpackaged.so.1.0", self.lib / "libpackaged.so.1")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual("", result.stderr)

    def test_a_file_dropped_outside_dpkg_fails_with_its_path(self) -> None:
        dropped = self.lib / "libpcre2-8.so.0"
        dropped.write_bytes(b"\x7fELF from a setup step")
        result = self.check(self.lib / "libpackaged.so.1", dropped)
        self.assertEqual(1, result.returncode)
        self.assertEqual("%s: not installed by any dpkg package\n" % dropped, result.stderr)

    def test_a_packaged_file_overwritten_fails_with_md5_mismatch(self) -> None:
        packaged = self.lib / "libpackaged.so.1.0"
        content = bytearray(packaged.read_bytes())
        content[-1] ^= 1
        packaged.write_bytes(bytes(content))
        result = self.check(self.lib / "libpackaged.so.1")
        self.assertEqual(1, result.returncode)
        self.assertIn("%s: md5 mismatch with package libpackaged1:amd64" % packaged, result.stderr)

    def test_a_packaged_symlink_to_a_foreign_file_fails_on_the_file(self) -> None:
        foreign = self.lib / "libpackaged.so.1.9"
        foreign.write_bytes(b"\x7fELF newer, from elsewhere")
        (self.lib / "libpackaged.so.1").unlink()
        (self.lib / "libpackaged.so.1").symlink_to(foreign.name)
        result = self.check(self.lib / "libpackaged.so.1")
        self.assertEqual(1, result.returncode)
        self.assertEqual("%s: not installed by any dpkg package\n" % foreign, result.stderr)

    def test_the_release_build_refuses_what_the_check_refuses(self) -> None:
        bundle = (ROOT / "scripts/build-php-bundle.sh").read_text(encoding="utf-8")
        release = (ROOT / "scripts/build-release-linux.sh").read_text(encoding="utf-8")
        for copied in ('check_provenance "${php_library}"\ncp -L "${php_library}"',
                       'check_provenance "${library_path}"\n            cp -L "${library_path}"',
                       'check_provenance "${module_file}"\n    cp "${module_file}"'):
            self.assertIn(copied, bundle)
        self.assertIn("PAM_BUNDLE_PROVENANCE=${PAM_BUNDLE_PROVENANCE:-strict}", release)


if __name__ == "__main__":
    unittest.main()
