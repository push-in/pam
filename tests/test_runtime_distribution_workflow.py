import hashlib
import json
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
        bundle = (ROOT / "scripts/build-php-bundle.sh").read_text(encoding="utf-8")
        self.assertIn("modules='timezonedb opcache ", bundle)
        self.assertIn('export PAM_HOME="${pam_install_root}/share/pam"', macos)
        self.assertIn('export PATH="${pam_install_root}/bin:${PATH}"', macos)

        workflow = (ROOT / ".github/workflows/ci.yml").read_text(encoding="utf-8")
        self.assertIn("composer_child_version", workflow)
        self.assertIn('test "${composer_child_version}" = "${embedded_version}"', workflow)

    def test_bin_php_is_the_launcher_marked_as_php(self) -> None:
        # #528: bin/php execs bin/pam with PAM_AS_PHP=1 (`php --version` then
        # answers like the PHP CLI); bin/pam-run does not set it.
        for script, delimiter in (("scripts/package-runtime.sh", "LAUNCHER"), ("scripts/package-runtime-macos.sh", "EOF")):
            with self.subTest(script=script):
                source = (ROOT / script).read_text(encoding="utf-8")
                launcher = re.search(
                    r"^cat > \"\$\{package_root\}/bin/pam-run\" <<'%s'\n(.*?)^%s$" % (delimiter, delimiter),
                    source, re.MULTILINE | re.DOTALL)
                self.assertIsNotNone(launcher)
                generate = re.search(r"^sed .*bin/php\"\n(?:.*bin/php\"\n)*", source, re.MULTILINE)
                self.assertIsNotNone(generate)
                with tempfile.TemporaryDirectory(prefix="pam-bin-php-") as directory:
                    package = Path(directory)
                    (package / "bin").mkdir()
                    (package / "bin/pam-run").write_text(launcher.group(1), encoding="utf-8")
                    (package / "bin/pam").write_text(
                        '#!/bin/sh\nprintf \'%s|\' "${PAM_AS_PHP-unset}" "$@"\n', encoding="utf-8")
                    for name in ("pam", "pam-run"):
                        (package / "bin" / name).chmod(0o755)
                    subprocess.run(["sh", "-eu", "-c", generate.group(0)], check=True,
                                   env={"package_root": directory, "PATH": "/usr/bin:/bin"})
                    def run(name: str) -> str:
                        return subprocess.run([str(package / "bin" / name), "--version", "a b"], check=True,
                                              capture_output=True, text=True,
                                              env={"PATH": "/usr/bin:/bin"}).stdout
                    self.assertEqual(run("php"), "1|--version|a b|")
                    self.assertEqual(run("pam-run"), "unset|--version|a b|")
                    self.assertTrue((package / "bin/php").stat().st_mode & 0o111)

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
        # timezonedb comes from its source repository at a release tag's
        # commit (card #611); scripts/check-timezonedb-release.py checks the pin.
        self.assertIn("timezonedb_version=2026.6\n", toolchain)
        self.assertIn("timezonedb_commit=708cb99391c9d16990f83c1d12af9a1b5f5b7002\n", toolchain)
        self.assertIn(
            "timezonedb_sha256=77cd44d6cdfdb4316fc99bddd6efe625a0bbe0158d09f92c8855b7eba2d6e334\n",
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
            "GD_PREFIX=${gd_prefix} PCRE2_PREFIX=${pcre2_prefix} PAM_THIRD_PARTY_NOTICES=${bundle_notices} \\\n"
            '    "${repository_root}/scripts/build-php-bundle.sh"',
            release,
        )
        # Card #348: the shared bundle's PCRE2 is the static engine's pinned
        # source, not packages.sury.org's, which can lag a security release.
        self.assertIn('"${c_root}/tools/build-pcre2.sh" shared "${pcre2_prefix}"', release)
        self.assertLess(
            release.index('if test "${variant}" = shared; then'),
            release.index("    pcre2_prefix=${WORK}/pcre2\n"),
        )
        pcre2 = (ROOT / "c/tools/build-pcre2.sh").read_text(encoding="utf-8")
        self.assertIn(
            """PCRE2_SHA256=$(sed -n 's/^PCRE2_SHA256=//p' "$here/build-static-php.sh")""",
            pcre2,
        )
        self.assertNotRegex(pcre2, r"(?m)^PCRE2_(VERSION|SHA256)=[0-9a-f.]")
        # The development and CI bundle too: the e2e suite (pcre-jit-skipzero)
        # and every workflow that runs scripts/build-c.sh test that PCRE2.
        build_c = (ROOT / "scripts/build-c.sh").read_text(encoding="utf-8")
        self.assertIn('"${repository_root}/c/tools/build-pcre2.sh" shared "${pcre2_prefix}"', build_c)
        self.assertIn(
            'PCRE2_PREFIX=${pcre2_prefix} "${repository_root}/scripts/build-php-bundle.sh" "${php_dist}"',
            build_c,
        )
        self.assertNotIn('\n            "${repository_root}/scripts/build-php-bundle.sh"', build_c)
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

    def test_android_runtime_links_the_pinned_pcre2(self) -> None:
        # Card #862: php-src's pcre2lib lags PCRE2's security releases (PHP
        # 8.5.14 bundles 10.44), so the Android runtime builds the pin of
        # c/tools/build-static-php.sh and configures PHP against it.
        android = (ROOT / "runtime-builder/android/build.sh").read_text(encoding="utf-8")
        self.assertIn('"${PAM_ROOT}/c/tools/build-pcre2.sh" static "${pcre2}"', android)
        self.assertIn("            --with-external-pcre \\\n            --with-pcre-jit=no\n", android)
        self.assertIn('PCRE2_CFLAGS="-I${pcre2}/include"', android)
        self.assertIn('PCRE2_LIBS="-L${pcre2}/lib -lpcre2-8"', android)
        self.assertIn("^#define (HAVE_BUNDLED_PCRE|HAVE_PCRE_JIT_SUPPORT) ", android)
        # pam-native links every lib/*.a of the runtime next to libphp.a.
        self.assertIn('cp "${pcre2}/lib/libpcre2-8.a" "${destination}/lib/libpcre2-8.a"', android)
        self.assertIn('cp "${pcre2}/include/pcre2.h" "${destination}/include/pcre2.h"', android)
        # Every build runs the regex contract against the pin where it can.
        self.assertIn(
            'PCRE2_PIN="$(sed -n \'s/^PCRE2_VERSION=//p\' "${PAM_ROOT}/c/tools/build-static-php.sh")"',
            android,
        )
        self.assertIn('smoke_abi "${android_abi}" "${clang_prefix}" "${destination}"', android)
        self.assertIn('"${PAM_ROOT}/runtime-builder/smoke/pcre.php" "${PCRE2_PIN}"', android)
        self.assertLess(
            android.index('cp "${pcre2}/lib/libpcre2-8.a"'),
            android.index('    smoke_abi "${android_abi}"'),
        )
        contract = (ROOT / "runtime-builder/smoke/pcre.php").read_text(encoding="utf-8")
        self.assertIn("check('PCRE_VERSION is the pin', explode(' ', PCRE_VERSION)[0], $pin);", contract)
        self.assertIn("check('no JIT', PCRE_JIT_SUPPORT, false);", contract)
        self.assertIn("{65535,}", contract)
        pcre2 = (ROOT / "c/tools/build-pcre2.sh").read_text(encoding="utf-8")
        self.assertIn("--disable-shared --enable-static", pcre2)
        self.assertIn("--disable-jit --enable-unicode", pcre2)
        self.assertIn("the static PCRE2 must not compile in the JIT", pcre2)

    def test_apple_runtimes_link_the_pinned_pcre2(self) -> None:
        # Card #862: the iOS and tvOS slices and the macOS engine build the
        # same pinned static PCRE2 as the Android runtime, never php-src's
        # pcre2lib, and the runtime revision says the binaries changed.
        ios = (ROOT / "runtime-builder/ios/build.sh").read_text(encoding="utf-8")
        self.assertIn(
            "pcre2_pin=$(sed -n 's/^PCRE2_VERSION=//p' \"${pam_root}/c/tools/build-static-php.sh\")",
            ios,
        )
        self.assertIn('"${pam_root}/c/tools/build-pcre2.sh" static "${build_root}/pcre2-${name}"', ios)
        self.assertIn('BUILD="${host:+$(uname -m)-apple-darwin}"', ios)
        self.assertEqual(ios.count('PCRE2_CFLAGS="-I${pcre2}/include"'), 2)
        self.assertEqual(ios.count('PCRE2_LIBS="-L${pcre2}/lib -lpcre2-8"'), 2)
        self.assertEqual(ios.count("--with-external-pcre --with-pcre-jit=no"), 2)
        self.assertNotRegex(ios, r"(?<!--with-external-pcre) --with-pcre-jit=no")
        self.assertIn("^#define (HAVE_BUNDLED_PCRE|HAVE_PCRE_JIT_SUPPORT) ", ios)
        self.assertIn('verify_pcre2 "${install}" "iOS ${name}"', ios)
        self.assertIn('verify_pcre2 "${install}" "macOS"', ios)
        # iOS and tvOS: PCRE2 inside libphp.a, checked by member name.
        self.assertIn('"${install}/lib/libphp.a" "${pcre2}/lib/libpcre2-8.a"', ios)
        self.assertIn("grep -qx 'libpcre2_8_la-pcre2_compile.o'", ios)
        self.assertIn("grep -qx 'pcre2_compile.o'", ios)
        self.assertEqual(ios.count('cp "${pcre2}/include/pcre2.h" "${install}/include/php/ext/pcre/pcre2.h"'), 2)
        # macOS: the regex contract runs in the libphp.dylib just built, and
        # the notices take PCRE2's source.
        self.assertIn('"${smoke}" "${pam_root}/runtime-builder/smoke/pcre.php" "${pcre2_pin}"', ios)
        self.assertIn('cat "${pcre2}/third-party/used.txt"', ios)
        self.assertIn('cp "${pcre2}"/third-party/sources/* "${build_root}/"', ios)
        self.assertLess(ios.index('verify_pcre2 "${install}" "macOS"'), ios.index('"${smoke}" "${pam_root}'))
        # build-pcre2.sh works with Apple's tools: target flags, --build and
        # the strip flag Apple's strip knows; sources.sh hashes with shasum.
        pcre2 = (ROOT / "c/tools/build-pcre2.sh").read_text(encoding="utf-8")
        self.assertIn('configure_cross+=("--build=$BUILD")', pcre2)
        self.assertIn('LDFLAGS="$TARGET_CFLAGS"', pcre2)
        self.assertIn('"$STRIP" -S "$prefix/lib/libpcre2-8.a"', pcre2)
        self.assertNotIn('"$STRIP" --strip-debug', pcre2)
        sources = (ROOT / "c/tools/sources.sh").read_text(encoding="utf-8")
        self.assertIn("shasum -a 256", sources)
        catalog = json.loads((ROOT / "runtime/catalog.json").read_text(encoding="utf-8"))
        for runtime_id, release in catalog["releases"].items():
            self.assertGreaterEqual(release["runtimeRevision"], 2, runtime_id)
            self.assertTrue(runtime_id.endswith(f"-r{release['runtimeRevision']}"), runtime_id)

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
        self.assertEqual(workflow.count("needs: release-preflight"), 4)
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

    def test_only_the_attest_jobs_get_oidc_and_they_attest_only_checked_files(self) -> None:
        # #217, #1361: with id-token: write, every step of a job can request a
        # provenance attestation of this repository for any file. The NDK,
        # the SDK tools and the PHP sources run in android-runtime, so only
        # attest and attest-assets get OIDC: they check nothing out, download
        # by artifact ID, check each file against the digest its producing job
        # reported, and attest the paths of that check, never a glob or a
        # literal path another job's artifact could have put in dist/.
        release = (ROOT / ".github/workflows/release.yml").read_text(encoding="utf-8")
        build = (ROOT / ".github/workflows/release-build.yml").read_text(encoding="utf-8")
        validation = (ROOT / ".github/workflows/platform-validation.yml").read_text(encoding="utf-8")

        def jobs(workflow: str) -> dict[str, str]:
            section = workflow[workflow.index("\njobs:\n") + 6:]
            names = list(re.finditer(r"^  ([a-z0-9-]+):\n", section, re.MULTILINE))
            return {
                match.group(1): section[match.end():names[i + 1].start() if i + 1 < len(names) else len(section)]
                for i, match in enumerate(names)
            }

        release_jobs = jobs(release)
        self.assertIn("\npermissions:\n  contents: read\n\n", release)
        for name, body in release_jobs.items():
            signs = "id-token:" in body or "attestations: write" in body or "actions/attest@" in body
            self.assertEqual(signs, name in ("attest", "attest-assets"), name)
        self.assertNotIn("actions/attest", build)
        self.assertNotIn("id-token", build)

        for name in ("attest", "attest-assets"):
            body = release_jobs[name]
            self.assertIn(
                "    permissions:\n      contents: read\n      id-token: write\n      attestations: write\n", body
            )
            uses = re.findall(r"^\s+(?:- )?uses: (\S+)", body, re.MULTILINE)
            pinned = re.findall(r"^\s+(?:- )?uses: ([^@\s]+)@[0-9a-f]{40} # v", body, re.MULTILINE)
            self.assertEqual(len(uses), len(pinned), name)
            self.assertLessEqual(set(pinned), {"actions/download-artifact", "actions/attest"}, name)
            for forbidden in ("checkout", "scripts/", "python", "php ", "git ", "gh ", "curl", "./", "pattern:", "name: pam-"):
                self.assertNotIn(forbidden, body, f"{name} must not run or fetch {forbidden!r}")
            self.assertIn("artifact-ids: ", body)
            self.assertIn("''|*[!0-9]*) echo \"::error::", body)
            self.assertIn("[[ \"$1\" =~ ^[0-9a-f]{64}\\ \\ (.+)$ ]] || [ \"${BASH_REMATCH[1]}\" != \"$2\" ]", body)
            self.assertIn("sha256sum --check --strict -- ", body)
            paths = re.findall(r"^\s+subject-path: (.*)$", body, re.MULTILINE)
            self.assertTrue(paths, name)
            for path in paths:
                self.assertRegex(path, r"^\$\{\{ steps\.subjects\.outputs\.[a-z]+ \}\}$", name)

        attest = release_jobs["attest"]
        assets = release_jobs["attest-assets"]
        targets = ("linux-x86_64", "linux-aarch64", "macos-arm64", "macos-x86_64")
        for target in targets:
            key = target.replace("-", "_")
            self.assertIn(f'check "${{{key.upper()}_SUBJECT}}" "pam-${{PAM_RELEASE_TAG}}-{target}.tar.gz"', attest)
            self.assertIn(f"${{{{ needs.build.outputs.{key}_artifact_id }}}}", attest)
            self.assertIn(f"value: ${{{{ jobs.build{'' if target.startswith('linux') else '-macos'}.outputs.{key}_subject }}}}", build)
            self.assertIn(f"      {key}_subject: ${{{{ steps.report.outputs.{key}_subject }}}}\n", build)
        self.assertEqual(build.count("      - name: Report the archive to attest\n        id: report\n"), 2)
        self.assertIn('printf \'%s_subject=%s\\n\' "${key}" "$(sha256sum -- "pam-${PAM_VERSION}-${PAM_TARGET}.tar.gz")"', build)
        self.assertIn('printf \'%s_subject=%s\\n\' "${key}" "$(shasum -a 256 -- "pam-${PAM_VERSION}-${PAM_TARGET}.tar.gz")"', build)
        self.assertIn('(cd dist && sha256sum --check --strict -- "${RUNNER_TEMP}/archives.sha256")\n', attest)
        self.assertIn(
            '(cd dist && sha256sum --check --strict -- "${RUNNER_TEMP}/runtime.sha256" "${RUNNER_TEMP}/installer.sha256")\n',
            assets,
        )
        self.assertIn('check "${ANDROID_RUNTIME_SUBJECT}" pam-android-runtime.tar.gz\n', assets)
        self.assertIn('check "${INSTALLER_SUBJECT}" install.sh\n', assets)
        self.assertIn("    needs: [android-runtime, installer]\n", assets)
        self.assertIn(
            'run: echo "sha256=$(sha256sum -- pam-android-runtime.tar.gz)" >>"${GITHUB_OUTPUT}"', release_jobs["android-runtime"]
        )
        self.assertIn('run: echo "sha256=$(sha256sum -- install.sh)" >>"${GITHUB_OUTPUT}"', release_jobs["installer"])
        publish = release_jobs["publish"]
        for need in ("attest", "attest-assets", "installer"):
            self.assertRegex(publish, rf"needs: \[[^\]]*\b{need}\b[^\]]*\]")
        # The installer published is the one attest-assets attested.
        self.assertIn('printf \'%s\\n\' "${INSTALLER_SUBJECT}" | sha256sum --check --strict -\n', publish)
        # publish downloads the archives by artifact ID, never by a name
        # pattern another job's artifact could match, publishes only the files
        # whose digests the jobs reported, and writes each .sha256 asset from
        # that digest.
        self.assertNotIn("pattern:", publish)
        self.assertRegex(publish, r"needs: \[[^\]]*\bandroid-runtime\b[^\]]*\]")
        ids = re.search(r"^\s+artifact-ids: (.*)$", publish, re.MULTILINE)
        self.assertIsNotNone(ids)
        self.assertEqual(
            ids.group(1).split(","),
            [f"${{{{ needs.build.outputs.{target.replace('-', '_')}_artifact_id }}}}" for target in targets]
            + ["${{ needs.android-runtime.outputs.artifact-id }}"],
        )
        for target in targets:
            key = target.replace("-", "_")
            self.assertIn(f"{key.upper()}_SUBJECT: ${{{{ needs.build.outputs.{key}_subject }}}}\n", publish)
        self.assertIn("ANDROID_RUNTIME_SUBJECT: ${{ needs.android-runtime.outputs.subject }}\n", publish)
        self.assertIn('(cd dist && sha256sum --check --strict -- "${RUNNER_TEMP}/assets.sha256")\n', publish)
        self.assertIn('if [ "${found}" != "${expected}" ]; then\n', publish)
        self.assertIn('printf \'%s\\n\' "${line}" >"dist/${line:66}.sha256"\n', publish)
        # Pull requests rehearse the attest job without attesting, so a broken
        # matrix output fails there and not on a release tag.
        rehearsal = jobs(validation)["release-digests"]
        self.assertNotIn("id-token", rehearsal)
        for target in targets:
            self.assertIn(f'"pam-${{PAM_RELEASE_TAG}}-{target}.tar.gz"', rehearsal)
        self.assertIn("sha256sum --check --strict -- ", rehearsal)

    def test_packaged_native_sdk_carries_no_vcs_metadata_or_build_output(self) -> None:
        # Card #736: the macOS archive shipped share/pam/native/.git (25 MB of
        # every v2.2.38 macOS tarball); the Linux one left it out. Both copies
        # exclude it and fail closed through scripts/check-native-tree.sh.
        linux = (ROOT / "scripts/package-runtime.sh").read_text(encoding="utf-8")
        macos = (ROOT / "scripts/package-runtime-macos.sh").read_text(encoding="utf-8")
        copy_end = '    tar -C "${package_root}/share/pam/native" -xf -\n'
        for script, check in (
            (linux, '"${repository_root}/scripts/check-native-tree.sh" "${package_root}/share/pam/native"\n'),
            (macos, 'scripts/check-native-tree.sh "${package_root}/share/pam/native"\n'),
        ):
            excluded = "    --exclude='./.git' \\\n    -C pam-native -cf - . |\n" + copy_end
            self.assertTrue(excluded in script, "the copy must leave ./.git out")
            self.assertTrue(copy_end + check in script, "the copy must be checked right after it")
        # A build-* exclusion on macOS would also drop scripts/build-ios-engine.sh,
        # which `pam mobile` tells macOS users to run from share/pam/native.
        self.assertNotIn("--exclude='*/build-*'", macos)

        check = ROOT / "scripts/check-native-tree.sh"
        with tempfile.TemporaryDirectory() as temporary:
            native = Path(temporary) / "native"
            (native / "scripts").mkdir(parents=True)
            (native / "scripts/build-ios-engine.sh").write_text("#!/bin/sh\n", encoding="utf-8")
            (native / "docs").mkdir()
            (native / "docs" / "build-hygiene.md").write_text("# Build\n", encoding="utf-8")
            (native / ".gitignore").write_text("build/\n", encoding="utf-8")
            (native / ".github").mkdir()

            def run() -> subprocess.CompletedProcess:
                return subprocess.run(
                    [str(check), str(native)], capture_output=True, text=True, check=False
                )

            clean = run()
            self.assertEqual(clean.returncode, 0, clean.stderr)
            self.assertEqual(clean.stderr, "")

            for planted in (".git/objects", "plugins/kit/.git", "engine/build-ios", "android/app/build"):
                path = native / planted
                if planted.endswith("/.git"):
                    path.parent.mkdir(parents=True)
                    path.write_text("gitdir: /elsewhere\n", encoding="utf-8")
                else:
                    path.mkdir(parents=True)
                result = run()
                self.assertEqual(result.returncode, 65, planted)
                self.assertIn(planted.removesuffix("/objects"), result.stderr)
                top = native / planted.split("/")[0]
                subprocess.run(["rm", "-rf", "--", str(top)], check=True)
            self.assertEqual(run().returncode, 0)

        self.assertTrue(os.access(check, os.X_OK))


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


@unittest.skipUnless(shutil.which("pkg-config"), "pkg-config is not installed")
class StaticCurlPkgConfigTest(unittest.TestCase):
    """The libcurl.pc PHP's configure reads in c/tools/build-static-php.sh (#354).

    A static-only curl lists libcurl.a's dependencies in Libs. libssh2,
    libldap and liblber have no shared library in the bundle, so the check
    found them only in a build machine with their -dev packages installed."""

    STATIC_PC = """prefix=/build/prefix
exec_prefix=${prefix}
libdir=/build/prefix/lib
includedir=${prefix}/include
supported_features="SSL GSS-API Kerberos"

Name: libcurl
Description: Library to transfer files with ftp, http, etc.
Version: 7.81.0
Libs: -L${libdir} -lcurl -lnghttp2 -lssh2 -lpsl -lssl -lcrypto -lgssapi_krb5 -llber -lldap -lz
Libs.private: -lnghttp2 -lssh2 -lpsl -lssl -lcrypto -lgssapi_krb5 -llber -lldap -lz
Requires.private: libnghttp2
Cflags: -I${includedir}
"""

    def rewrite(self, pc_text: str) -> subprocess.CompletedProcess[str]:
        script = (ROOT / "c/tools/build-static-php.sh").read_text(encoding="utf-8")
        start = script.index('sed -i -e "s#^libdir=.*#libdir=$DEV#" -e \'s#^Libs:')
        end = script.index("exit 1; }", start) + len("exit 1; }")
        with tempfile.TemporaryDirectory() as work:
            prefix = Path(work) / "prefix"
            (prefix / "lib/pkgconfig").mkdir(parents=True)
            pc = prefix / "lib/pkgconfig/libcurl.pc"
            pc.write_text(pc_text, encoding="utf-8")
            env = {**os.environ, "PREFIX": str(prefix), "DEV": f"{work}/dev"}
            # twice: a kept WORK runs it again on an already rewritten file
            for _ in range(2):
                result = subprocess.run(
                    ["bash", "-c", "set -e\n" + script[start:end]],
                    env=env, capture_output=True, text=True, check=False,
                )
                if result.returncode != 0:
                    return result
            self.rewritten = pc.read_text(encoding="utf-8")
            self.dev = f"{work}/dev"
            return result

    def test_configure_links_the_bundles_shared_libcurl_alone(self) -> None:
        result = self.rewrite(self.STATIC_PC)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn(f"libdir={self.dev}\n", self.rewritten)
        self.assertIn("Libs: -L${libdir} -lcurl\n", self.rewritten)
        self.assertNotIn(".private:", self.rewritten)
        # the feature list build-curl-ldap.sh checks stays
        self.assertIn('supported_features="SSL GSS-API Kerberos"', self.rewritten)

    def test_a_libcurl_pc_it_cannot_reduce_stops_the_build(self) -> None:
        result = self.rewrite(self.STATIC_PC.replace("Libs: -L", "Libs:  -L").replace("\nLibs:", "\nLibs : "))
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("libcurl.pc still names more than the shared libcurl", result.stderr)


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

    def test_strict_names_every_refused_file_then_builds_no_bundle(self) -> None:
        # build-php-bundle.sh with a stand-in php-config and patchelf: libphp
        # and opcache are package files, timezonedb is the exempt source build,
        # and bcmath and ctype were dropped outside dpkg.
        prefix = self.directory / "php"
        extensions = prefix / "extensions"
        extensions.mkdir(parents=True)
        packaged = {self.lib / "libphp.so": b"\x7fELF php embed", extensions / "opcache.so": b"\x7fELF opcache"}
        for path, content in packaged.items():
            path.write_bytes(content)
        (self.admindir / "info/libpackaged1:amd64.list").write_text(
            "".join("%s\n" % path for path in packaged), encoding="utf-8"
        )
        (self.admindir / "info/libpackaged1:amd64.md5sums").write_text(
            "".join("%s  %s\n" % (hashlib.md5(content).hexdigest(), str(path).lstrip("/"))
                    for path, content in packaged.items()),
            encoding="utf-8",
        )
        for module in ("timezonedb", "bcmath", "ctype"):
            (extensions / ("%s.so" % module)).write_bytes(b"\x7fELF " + module.encode())
        tools = self.directory / "bin"
        tools.mkdir()
        (tools / "php-config").write_text(
            "#!/bin/sh\ncase $1 in\n"
            "--prefix) echo %s ;;\n--lib-dir) echo %s ;;\n--version) echo 8.5.1 ;;\n"
            "--phpapi) echo 20990101 ;;\n--extension-dir) echo %s ;;\nesac\n" % (prefix, self.lib, extensions),
            encoding="utf-8",
        )
        (tools / "patchelf").write_text("#!/bin/sh\nexit 0\n", encoding="utf-8")
        for tool in tools.iterdir():
            tool.chmod(0o755)
        bundle = self.directory / "bundle"
        result = subprocess.run(
            [str(ROOT / "scripts/build-php-bundle.sh"), str(bundle)],
            env={**os.environ, "DPKG_ADMINDIR": str(self.admindir), "PAM_BUNDLE_PROVENANCE": "strict",
                 "PHP_CONFIG": str(tools / "php-config"), "PATH": "%s:%s" % (tools, os.environ["PATH"])},
            capture_output=True,
            text=True,
            check=False,
        )
        self.assertEqual(69, result.returncode, result.stderr)
        for module in ("bcmath", "ctype"):
            self.assertIn("Refusing to bundle %s/%s.so:" % (extensions, module), result.stderr)
            self.assertIn("\n  %s/%s.so\n" % (extensions, module), result.stderr)
        self.assertIn("PAM_BUNDLE_PROVENANCE=strict refused 2 file(s); the bundle is not built:", result.stderr)
        self.assertNotIn("timezonedb", result.stderr)
        self.assertNotIn("opcache", result.stderr)
        self.assertFalse(bundle.exists())

    def test_the_release_build_refuses_what_the_check_refuses(self) -> None:
        bundle = (ROOT / "scripts/build-php-bundle.sh").read_text(encoding="utf-8")
        release = (ROOT / "scripts/build-release-linux.sh").read_text(encoding="utf-8")
        for copied in ('check_provenance "${php_library}"\ncp -L "${php_library}"',
                       'check_provenance "${library_path}"\n            cp -L "${library_path}"',
                       'check_provenance "${module_file}"\n    fi\n    cp "${module_file}"'):
            self.assertIn(copied, bundle)
        # Only the source-built timezonedb skips the check among the extensions.
        self.assertIn('if test "${module}" != timezonedb; then\n        check_provenance', bundle)
        self.assertEqual(1, bundle.count('!= timezonedb'))
        self.assertIn("PAM_BUNDLE_PROVENANCE=${PAM_BUNDLE_PROVENANCE:-strict}", release)


if __name__ == "__main__":
    unittest.main()
