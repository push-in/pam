import os
import re
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


def stale_release_defaults(root: Path) -> list[str]:
    """Defaults that must name the PAM release in c/src/pamc.h, but do not.

    The skeleton's Dockerfile and the Helm chart install whatever PAM release
    they name when the user passes no override, so a stale default ships a
    runtime without the security fixes of every release since.
    """
    pamc = (root / "c/src/pamc.h").read_text(encoding="utf-8")
    version = re.search(r'^#define PAMC_VERSION "([^"]+)"$', pamc, re.MULTILINE)
    if version is None:
        return ["c/src/pamc.h: no PAMC_VERSION"]
    expected = version.group(1)
    defaults = (
        ("packages/skeleton/Dockerfile", r"^ARG PAM_VERSION=(\S*)$", f"v{expected}"),
        ("deploy/helm/nimbus/Chart.yaml", r'^appVersion: "([^"]*)"$', expected),
    )
    stale = []
    for name, pattern, wanted in defaults:
        found = re.findall(pattern, (root / name).read_text(encoding="utf-8"), re.MULTILINE)
        if found != [wanted]:
            stale.append(f"{name}: {found or 'no default'}, expected {wanted}")
    return stale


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

    def test_image_and_chart_default_to_the_current_release(self) -> None:
        # RELEASE.md: the version pull request moves both defaults with PAMC_VERSION.
        self.assertEqual(stale_release_defaults(ROOT), [])

        with tempfile.TemporaryDirectory(prefix="pam-release-defaults-") as directory:
            copy = Path(directory)
            for name in ("c/src/pamc.h", "packages/skeleton/Dockerfile", "deploy/helm/nimbus/Chart.yaml"):
                (copy / name).parent.mkdir(parents=True, exist_ok=True)
                (copy / name).write_text((ROOT / name).read_text(encoding="utf-8"), encoding="utf-8")
            pamc = copy / "c/src/pamc.h"
            pamc.write_text(
                re.sub(r'(#define PAMC_VERSION ")[^"]+"', r'\g<1>97.0.0"', pamc.read_text(encoding="utf-8")),
                encoding="utf-8",
            )
            stale = stale_release_defaults(copy)
            self.assertEqual(len(stale), 2, stale)
            self.assertIn("packages/skeleton/Dockerfile", stale[0])
            self.assertIn("expected v97.0.0", stale[0])
            self.assertIn("expected 97.0.0", stale[1])

            # A second, unpinned ARG line must not pass for the pinned one.
            dockerfile = copy / "packages/skeleton/Dockerfile"
            dockerfile.write_text("ARG PAM_VERSION=v97.0.0\nARG PAM_VERSION=v1.0.0\n", encoding="utf-8")
            self.assertTrue(any("Dockerfile" in line for line in stale_release_defaults(copy)))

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

    def test_linux_gd_is_built_from_pinned_sources_without_heif(self) -> None:
        # Card #385: jammy's libheif and AVIF codecs get fixes only through
        # Ubuntu Pro. One script builds libgd for the static engine and for
        # the shared aarch64 bundle, which must not ship the system's chain.
        gd = (ROOT / "c/tools/build-gd.sh").read_text(encoding="utf-8")
        self.assertIn("--without-heif", gd)
        self.assertIn("Support for HEIF library: *no", gd)
        self.assertIn('. "$here/sources.sh"', gd)
        static_php = (ROOT / "c/tools/build-static-php.sh").read_text(encoding="utf-8")
        self.assertIn('"$here/build-gd.sh" static "$PREFIX"', static_php)
        self.assertNotIn("libgd-dev", static_php)
        release = (ROOT / "scripts/build-release-linux.sh").read_text(encoding="utf-8")
        self.assertIn('"${c_root}/tools/build-gd.sh" shared "${gd_prefix}"', release)
        self.assertIn(
            'GD_PREFIX=${gd_prefix} PAM_THIRD_PARTY_NOTICES=${bundle_notices} "${repository_root}/scripts/build-php-bundle.sh"',
            release,
        )
        # Card #566: only the shared variant ships the bundle's notices; every
        # release archive must have its own (the static SDK's on x86_64).
        shared = release.index('if test "${variant}" = shared; then')
        self.assertLess(shared, release.index("    bundle_notices=required\n"))
        self.assertIn("bundle_notices=optional\n", release)
        self.assertIn(
            '(cd "${repository_root}" && PAM_THIRD_PARTY_NOTICES=required \\\n    scripts/package-runtime.sh',
            release,
        )
        package = (ROOT / "scripts/package-runtime.sh").read_text(encoding="utf-8")
        self.assertIn('elif test "${PAM_THIRD_PARTY_NOTICES:-optional}" = required; then', package)
        # The vendored code's notices fail closed in the release containers.
        for script in ("scripts/build-php-bundle.sh", "c/tools/build-static-php.sh"):
            text = (ROOT / script).read_text(encoding="utf-8")
            self.assertIn("scripts/vendored-third-party.sh", text)
            self.assertNotIn("ls-files c/third_party", text)
        bundle = (ROOT / "scripts/build-php-bundle.sh").read_text(encoding="utf-8")
        self.assertIn('LD_LIBRARY_PATH="${bundle_root}/lib" ldd', bundle)
        self.assertIn('"${bundle_root}"/lib/libheif.so.*', bundle)

    def test_linux_archives_hold_no_gpl_code(self) -> None:
        # Card #566: PAM is Apache-2.0. libgd without libimagequant and TIFF
        # (jbigkit), on both Linux targets; the notices gate refuses GPL and
        # unlisted static LGPL, and lists the GPL code of earlier releases.
        gd = (ROOT / "c/tools/build-gd.sh").read_text(encoding="utf-8")
        for flag in ("--without-tiff", "--without-liq", "TIFF library: *no", "liq library: *no"):
            self.assertIn(flag, gd)
        self.assertNotIn("--with-tiff", gd)
        self.assertNotIn("--with-liq", gd)
        static_php = (ROOT / "c/tools/build-static-php.sh").read_text(encoding="utf-8")
        for gone in ("libimagequant", "libjbig", "libtiff", "libgomp"):
            self.assertNotIn(gone, static_php)
        self.assertIn('--static-lgpl "$here/third-party-static-lgpl.tsv"', static_php)
        # Card #571: the only LGPL code linked into the engine is PHP's own
        # (libbcmath, libmbfl); curl and OpenLDAP no longer bring any.
        static_lgpl = [line.split("\t", 1)[0]
                       for line in (ROOT / "c/tools/third-party-static-lgpl.tsv").read_text(encoding="utf-8").splitlines()
                       if line and not line.startswith("#")]
        self.assertEqual(["libbcmath (PHP ext/bcmath)", "libmbfl (PHP ext/mbstring)"], static_lgpl)
        for archive in ("libgnutls.a", "libhogweed.a", "libnettle.a", "libgmp.a", "libtasn1.a",
                        "libssh.a", "librtmp.a", "libidn2.a", "libunistring.a"):
            self.assertNotIn(archive, static_php)
        self.assertIn('"$here/build-curl-ldap.sh" static "$PREFIX"', static_php)
        self.assertIn('--include "$here/third-party-earlier-releases.txt"', static_php)
        bundle = (ROOT / "scripts/build-php-bundle.sh").read_text(encoding="utf-8")
        self.assertIn('--include "${repository_root}/c/tools/third-party-earlier-releases.txt"', bundle)
        for library in ("libtiff", "libjbig", "libimagequant"):
            self.assertIn(f'"${{bundle_root}}"/lib/{library}.so.*', bundle)
        earlier = (ROOT / "c/tools/third-party-earlier-releases.txt").read_text(encoding="utf-8")
        self.assertTrue(earlier.startswith("=" * 78 + "\n"))
        for package in ("libimagequant 2.17.0-1", "jbigkit 2.1-3.1ubuntu0.22.04.1", "x265 3.5-2"):
            self.assertIn(package, earlier)
        deps = (ROOT / ".github/scripts/install-c-build-deps.sh").read_text(encoding="utf-8")
        for package in ("meson", "ninja-build", "libxpm-dev", "libimagequant-dev"):
            self.assertIn(package, deps)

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


class LauncherHostPhpConfigTest(unittest.TestCase):
    """The launchers pin PAM's php.ini and conf.d, and save the host's own
    PHPRC and PHP_INI_SCAN_DIR for the package `bin` commands (#527)."""

    LAUNCHERS = {
        "linux": ("scripts/package-runtime.sh", "LAUNCHER"),
        "macos": ("scripts/package-runtime-macos.sh", "EOF"),
    }

    def launch(self, platform: str, environment: dict) -> dict:
        script, marker = self.LAUNCHERS[platform]
        text = (ROOT / script).read_text(encoding="utf-8")
        match = re.search(r"bin/pam-run\" <<'%s'\n(.*?)\n%s\n" % (marker, marker), text, re.S)
        self.assertIsNotNone(match, script)
        with tempfile.TemporaryDirectory(prefix="pam-launcher-") as root:
            os.makedirs(os.path.join(root, "bin"))
            launcher = os.path.join(root, "bin", "pam-run")
            with open(launcher, "w", encoding="utf-8") as handle:
                handle.write(match.group(1) + "\n")
            fake = os.path.join(root, "bin", "pam")
            with open(fake, "w", encoding="utf-8") as handle:
                handle.write("#!/bin/sh\nenv\n")
            os.chmod(launcher, 0o755)
            os.chmod(fake, 0o755)
            env = {"PATH": os.environ.get("PATH", "/usr/bin:/bin"), **environment}
            output = subprocess.run([launcher], env=env, capture_output=True, text=True, check=True).stdout
            seen = dict(line.split("=", 1) for line in output.splitlines() if "=" in line)
            real = os.path.realpath(root)
            return {key: value.replace(real, "<root>") for key, value in seen.items()}

    def test_the_host_configuration_is_saved_once_and_pams_is_pinned(self) -> None:
        for platform in self.LAUNCHERS:
            with self.subTest(platform=platform):
                seen = self.launch(platform, {"PHPRC": "/host/php.ini", "PHP_INI_SCAN_DIR": "/host/conf.d"})
                self.assertEqual("1", seen.get("PAM_HOST_PHP_SAVED"))
                self.assertEqual("/host/php.ini", seen.get("PAM_HOST_PHPRC"))
                self.assertEqual("/host/conf.d", seen.get("PAM_HOST_PHP_INI_SCAN_DIR"))
                self.assertEqual("<root>/etc/php.ini", seen.get("PHPRC"))
                self.assertEqual("<root>/etc/conf.d", seen.get("PHP_INI_SCAN_DIR"))

                seen = self.launch(platform, {"PHP_INI_SCAN_DIR": ""})
                self.assertEqual("", seen.get("PAM_HOST_PHP_INI_SCAN_DIR"), "an empty value is the host's too")
                self.assertNotIn("PAM_HOST_PHPRC", seen)

                seen = self.launch(platform, {})
                self.assertEqual("1", seen.get("PAM_HOST_PHP_SAVED"))
                self.assertNotIn("PAM_HOST_PHPRC", seen)
                self.assertNotIn("PAM_HOST_PHP_INI_SCAN_DIR", seen)

                # Under PAM (a script command running `pam` again): PAM's own
                # configuration is not the host's.
                seen = self.launch(platform, {"PAM_HOST_PHP_SAVED": "1", "PHPRC": "/pam/etc/php.ini",
                                              "PHP_INI_SCAN_DIR": "/pam/etc/conf.d", "PAM_HOST_PHPRC": "/host/php.ini"})
                self.assertEqual("/host/php.ini", seen.get("PAM_HOST_PHPRC"))
                self.assertNotIn("PAM_HOST_PHP_INI_SCAN_DIR", seen)


@unittest.skipUnless(
    shutil.which("cc") and shutil.which("readelf"), "needs a C compiler and readelf"
)
class ElfHardeningTest(unittest.TestCase):
    """scripts/check-elf-hardening.sh on package roots made of real ELFs."""

    PIE_NOW = ["-fPIE", "-pie", "-Wl,-z,relro,-z,now"]

    def setUp(self) -> None:
        self.work = Path(tempfile.mkdtemp(prefix="elf-hardening-"))
        self.addCleanup(shutil.rmtree, self.work)
        source = self.work / "main.c"
        source.write_text(
            "#include <stdio.h>\nint php(void);\n"
            "int main(void) { puts(\"pam\"); return php(); }\n",
            encoding="utf-8",
        )
        self.lib_source = self.work / "php.c"
        self.lib_source.write_text(
            "#include <stdio.h>\nint php(void) { return puts(\"php\") < 0; }\n",
            encoding="utf-8",
        )
        self.main_source = source

    def cc(self, output: Path, *flags: str, shared: bool = False) -> Path:
        output.parent.mkdir(parents=True, exist_ok=True)
        if shared:
            command = ["cc", "-shared", "-fPIC", str(self.lib_source), "-o", str(output)]
        else:
            command = ["cc", str(self.main_source), str(self.lib_source), "-o", str(output)]
        subprocess.run(command + list(flags), check=True)
        return output

    def check(self, root: Path, libs: str | None = None) -> subprocess.CompletedProcess:
        env = dict(os.environ)
        env.pop("PAM_ELF_HARDENED_LIBS", None)
        if libs is not None:
            env["PAM_ELF_HARDENED_LIBS"] = libs
        return subprocess.run(
            [str(ROOT / "scripts/check-elf-hardening.sh"), str(root)],
            env=env,
            capture_output=True,
            text=True,
        )

    def static_root(self, *engine_flags: str) -> Path:
        root = self.work / "static"
        # the front: position dependent, never checked
        self.cc(root / "bin/pam", "-no-pie")
        self.cc(root / "libexec/pam-engine", *engine_flags)
        return root

    def shared_root(self, pam_flags: list[str], php_flags: list[str]) -> Path:
        root = self.work / "shared"
        self.cc(root / "lib/libphp.so", "-Wl,-soname,libphp.so", *php_flags, shared=True)
        root.joinpath("bin").mkdir(parents=True, exist_ok=True)
        subprocess.run(
            ["cc", str(self.main_source), "-o", str(root / "bin/pam"),
             "-L" + str(root / "lib"), "-lphp", *pam_flags],
            check=True,
        )
        return root

    def test_static_engine_with_pie_and_full_relro_passes(self) -> None:
        result = self.check(self.static_root(*self.PIE_NOW))
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("libexec/pam-engine is PIE with full RELRO", result.stdout)

    def test_position_dependent_engine_is_refused(self) -> None:
        result = self.check(self.static_root("-no-pie", "-Wl,-z,relro,-z,now"))
        self.assertEqual(result.returncode, 70)
        self.assertIn("libexec/pam-engine is not position independent (ELF type EXEC", result.stderr)

    def test_lazy_binding_engine_is_refused(self) -> None:
        result = self.check(self.static_root("-fPIE", "-pie", "-Wl,-z,relro,-z,lazy"))
        self.assertEqual(result.returncode, 70)
        self.assertIn("libexec/pam-engine binds symbols lazily", result.stderr)
        self.assertNotIn("not position independent", result.stderr)

    def test_engine_without_relro_is_refused(self) -> None:
        result = self.check(self.static_root("-fPIE", "-pie", "-Wl,-z,norelro,-z,now"))
        self.assertEqual(result.returncode, 70)
        self.assertIn("libexec/pam-engine has no RELRO segment", result.stderr)

    def test_shared_layout_checks_bin_pam_and_libphp(self) -> None:
        root = self.shared_root(self.PIE_NOW, ["-Wl,-z,relro,-z,now"])
        result = self.check(root)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("bin/pam is PIE with full RELRO", result.stdout)

        lazy_php = self.shared_root(self.PIE_NOW, ["-Wl,-z,relro,-z,lazy"])
        result = self.check(lazy_php)
        self.assertEqual(result.returncode, 70)
        self.assertIn("lib/libphp.so binds symbols lazily", result.stderr)

        (lazy_php / "lib/libphp.so").unlink()
        result = self.check(lazy_php)
        self.assertEqual(result.returncode, 70)
        self.assertIn("lib/libphp.so is missing", result.stderr)

    def test_missing_engine_is_refused(self) -> None:
        root = self.work / "empty"
        root.joinpath("bin").mkdir(parents=True)
        result = self.check(root)
        self.assertEqual(result.returncode, 70)
        self.assertIn("bin/pam is missing", result.stderr)

    def test_listed_libraries_must_exist_with_full_relro(self) -> None:
        root = self.static_root(*self.PIE_NOW)
        self.cc(root / "lib/libavif.so.16", "-Wl,-z,relro,-z,now", shared=True)
        result = self.check(root, "libavif.so.16")
        self.assertEqual(result.returncode, 0, result.stderr)

        self.cc(root / "lib/libgd.so.3", "-Wl,-z,relro,-z,lazy", shared=True)
        result = self.check(root, "libgd.so.3 libavif.so.16")
        self.assertEqual(result.returncode, 70)
        self.assertIn("lib/libgd.so.3 binds symbols lazily", result.stderr)

        result = self.check(root, "libmissing.so.1")
        self.assertEqual(result.returncode, 70)
        self.assertIn("lib/libmissing.so.1 is missing", result.stderr)

    def test_release_build_links_and_packages_hardened(self) -> None:
        makefile = (ROOT / "c/Makefile").read_text(encoding="utf-8")
        self.assertIn("ENGINE_HARDENING := -Wl,-z,relro,-z,now", makefile)
        self.assertIn("$(EXTRA_LIBS) $(ENGINE_HARDENING)", makefile)
        static = (ROOT / "c/mk/static.mk").read_text(encoding="utf-8")
        self.assertIn("STATIC_PIE ?= 1", static)
        release = (ROOT / "scripts/build-release-linux.sh").read_text(encoding="utf-8")
        self.assertNotIn("STATIC_PIE", release)
        self.assertIn("export PAM_ELF_HARDENED_LIBS", release)
        self.assertIn('PAM_ELF_HARDENED_LIBS="libgd.so.3 ${PAM_ELF_HARDENED_LIBS}"', release)
        package = (ROOT / "scripts/package-runtime.sh").read_text(encoding="utf-8")
        self.assertIn('scripts/check-elf-hardening.sh" "${package_root}"', package)


if __name__ == "__main__":
    unittest.main()
