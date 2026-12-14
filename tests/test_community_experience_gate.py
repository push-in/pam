import os
import pathlib
import subprocess
import tempfile
import textwrap
import unittest


ROOT = pathlib.Path(__file__).resolve().parents[1]


class CommunityExperienceGateTest(unittest.TestCase):
    def test_gate_creates_and_develops_every_official_project_from_temp(self) -> None:
        script = (ROOT / "scripts/community-experience-gate.sh").read_text(encoding="utf-8")
        self.assertIn("mktemp -d -t pam-community-gate", script)
        self.assertIn('init "${directory}" --template "${template}" --no-interaction', script)
        self.assertIn('"${pam_bin}" dev .', script)
        self.assertIn("init_server raw", script)
        self.assertIn("init_server http", script)
        self.assertIn("init_server laravel", script)
        self.assertIn("init_mobile native", script)
        self.assertIn("init_mobile native-ui", script)
        self.assertIn("screencap -p", script)
        self.assertIn("PluginException", script)
        self.assertIn('if [[ -f "${directory}/composer.json" ]]', script)
        self.assertIn('composer.lock is missing in Composer project', script)
        self.assertIn('dependency artifacts unexpectedly exist in Composer-free project', script)
        self.assertNotIn('test -f "${directory}/composer.lock"', script)
        self.assertIn('exec setsid env PAM_PORT="${port}" "${pam_bin}" dev', script)
        self.assertIn('exec setsid "${pam_bin}" dev .', script)
        self.assertIn("stop_dev", script)
        self.assertIn("report_error", script)
        self.assertIn('local logcat_file=${gate_root}/$(basename "${directory}")-${label}-logcat.txt', script)
        self.assertIn("screenshot attempt", script)
        self.assertIn("Android launch proven", script)
        self.assertIn("parse-system-anr-wait.py", script)
        self.assertIn("for attempt in 1 2 3 4 5", script)

    def test_gate_runs_the_generated_native_tests_against_broken_screens(self) -> None:
        script = (ROOT / "scripts/community-experience-gate.sh").read_text(encoding="utf-8")
        everything = script.split("\n  all)\n", 1)[1].split(";;", 1)[0]
        self.assertIn("native_template_tests", everything)
        self.assertIn("for starter in blank tabs auth ecommerce chat showcase; do", script)
        for broken in ("'<p-buton '", "'@press=\"sumbit\"'", "'p-model=\"$emial\"'"):
            self.assertIn(broken, script)
        self.assertIn("src/Hello\\.pam:[0-9]+", script)

    def test_native_template_release_build_runs_on_the_emulator(self) -> None:
        script = (ROOT / "scripts/community-experience-gate.sh").read_text(encoding="utf-8")
        init_mobile = script.split("\ninit_mobile() {\n", maxsplit=1)[1].split("\n}\n", maxsplit=1)[0]
        self.assertIn('release_mobile "${directory}" "${application_id}"', init_mobile)
        release = script.split("\nrelease_mobile() {\n", maxsplit=1)[1].split("\n}\n", maxsplit=1)[0]
        # The pam-native the template resolved (vendor/), not a path repository.
        self.assertIn('"${pam_bin}" mobile build . --benchmark --abi x86_64', release)
        self.assertNotIn("repositories", release)
        self.assertIn('sha256sum --check', release)
        self.assertIn('adb install -r "${apk}"', release)
        self.assertIn("'Hello from persistent PHP' android-release", release)
        self.assertIn("'Native taps: 0'", release)
        self.assertIn("'Native taps: 1'", release)
        self.assertIn('assert_android_logcat_clean "${directory}" "${package}" android-release', release)
        self.assertIn('adb logcat -b crash -c', release)
        self.assertIn('"Process: ${package},"', script)

    def test_text_is_found_only_in_the_given_package(self) -> None:
        finder = ROOT / "scripts/find-android-text.py"
        hierarchy = (
            'UI hierchary dumped to: /sdcard/window.xml\n'
            '<hierarchy>'
            '<node package="dev.pam.app.debug" text="Native taps: 0" bounds="[0,0][10,10]" />'
            '<node package="dev.pam.app" text="Hello from persistent PHP" bounds="[0,0][100,40]" />'
            '<node package="dev.pam.app" text="" content-desc="Native taps: 0" bounds="[24,300][1056,444]" />'
            '<node package="dev.pam.app" text="Native taps: 1" bounds="[5,5][5,9]" />'
            '</hierarchy>'
        )

        def find(package: str, text: str, dump: str = hierarchy) -> str:
            return subprocess.run(
                ["python3", str(finder), package, text],
                input=dump,
                text=True,
                capture_output=True,
                check=True,
            ).stdout.strip()

        self.assertEqual(find("dev.pam.app", "Native taps: 0"), "540 372")
        self.assertEqual(find("dev.pam.app.debug", "Native taps: 0"), "5 5")
        self.assertEqual(find("dev.pam.app", "Hello from persistent PHP"), "50 20")
        self.assertEqual(find("dev.pam.app", "persistent PHP"), "50 20")
        # Zero-area nodes are not on screen.
        self.assertEqual(find("dev.pam.app", "Native taps: 1"), "")
        self.assertEqual(find("dev.pam.other", "Hello from persistent PHP"), "")
        self.assertEqual(find("dev.pam.app", "Hello", "uiautomator: ERROR"), "")
        self.assertEqual(find("dev.pam.app", "Hello", "<hierarchy><node"), "")
        usage = subprocess.run(["python3", str(finder)], capture_output=True, text=True)
        self.assertEqual(usage.returncode, 64)

    def test_release_publication_requires_a_real_first_run(self) -> None:
        workflow = (ROOT / ".github/workflows/release.yml").read_text(encoding="utf-8")
        self.assertIn("community-first-run:", workflow)
        self.assertIn("scripts/community-experience-gate.sh all", workflow)
        publish = workflow.split("\n  publish:\n", maxsplit=1)[1]
        self.assertIn("community-first-run", publish.split("\n    runs-on:", maxsplit=1)[0])

    def test_only_system_launcher_anr_wait_button_is_recovered(self) -> None:
        parser = ROOT / "scripts/parse-system-anr-wait.py"

        def parse(title: str, package: str = "android") -> str:
            hierarchy = (
                'UI hierchary dumped to: /sdcard/window.xml\n'
                '<hierarchy><node package="android" resource-id="android:id/alertTitle" '
                f'text="{title}" />'
                f'<node package="{package}" text="Wait" bounds="[100,200][300,260]" />'
                '</hierarchy>'
            )
            result = subprocess.run(
                ["python3", str(parser)],
                input=hierarchy,
                text=True,
                capture_output=True,
                check=True,
            )
            return result.stdout.strip()

        self.assertEqual(parse("Quickstep isn't responding"), "200 230")
        self.assertEqual(parse("Pixel Launcher isn't responding"), "200 230")
        self.assertEqual(parse("System UI isn't responding"), "200 230")
        self.assertEqual(parse("PAM Native isn't responding"), "")
        self.assertEqual(parse("Quickstep isn't responding", "dev.pam.app"), "")


# A stand-in for adb and one emulator with one app: enough state for the
# release journey (install, launch, render, tap, crash buffer). FAKE_SCENARIO
# picks the failure: crash (the app dies at launch), blank (PHP never
# renders, as when the release bundle lost src/), php-error (PAM Native logs
# an error) and dead-button (the tap never reaches PHP).
FAKE_ADB = textwrap.dedent(
    """\
    #!/usr/bin/env python3
    import os, pathlib, sys
    state = pathlib.Path(os.environ["FAKE_ADB_STATE"])
    scenario = os.environ.get("FAKE_SCENARIO", "ok")
    package = "dev.pam.communitygate"
    args = sys.argv[1:]
    with (state / "calls").open("a") as calls:
        calls.write(" ".join(args) + "\\n")
    def flag(name): return (state / name).exists()
    def taps(): return int((state / "taps").read_text()) if flag("taps") else 0
    if args[:1] == ["install"]:
        (state / "installed").touch()
    elif args[:3] == ["logcat", "-b", "crash"]:
        if args[3] == "-c":
            (state / "crash").unlink(missing_ok=True)
        elif flag("crash"):
            print((state / "crash").read_text())
    elif args[:1] == ["logcat"]:
        print("I PamNative: rendered")
        if scenario == "php-error":
            print("E PamNative: Uncaught Error: Class \\"App\\\\Hello\\" not found")
    elif args[:2] == ["exec-out", "screencap"]:
        sys.stdout.buffer.write(bytes.fromhex("PNG_HEX"))
    elif args[:3] == ["shell", "am", "start"] and flag("installed"):
        if scenario == "crash":
            (state / "crash").write_text(
                "--------- beginning of crash\\nE AndroidRuntime: FATAL EXCEPTION: main\\n"
                "E AndroidRuntime: Process: " + package + ", PID: 4242\\n")
        else:
            (state / "running").touch()
    elif args[:3] == ["shell", "am", "force-stop"]:
        if args[3] == package:
            (state / "running").unlink(missing_ok=True)
    elif args[:2] == ["shell", "pidof"]:
        if args[2] == package and flag("running"):
            print("4242")
        else:
            sys.exit(1)
    elif args[:3] == ["shell", "input", "tap"]:
        if scenario != "dead-button":
            pending = int((state / "pending").read_text()) if flag("pending") else 0
            (state / "pending").write_text(str(pending + 1))
            (state / "lag").write_text("3")
    elif args[:2] == ["shell", "uiautomator"]:
        print("UI hierchary dumped to: /sdcard/pam-community-window.xml")
    elif args[:2] == ["shell", "cat"]:
        # PHP re-renders a tap three window dumps later, like a busy device.
        if flag("lag"):
            lag = int((state / "lag").read_text()) - 1
            (state / "lag").write_text(str(lag))
            if lag <= 0:
                (state / "taps").write_text(str(taps() + int((state / "pending").read_text())))
                (state / "pending").unlink()
                (state / "lag").unlink()
        nodes = '<node package="com.android.launcher3" text="Hello from persistent PHP" bounds="[0,0][9,9]" />'
        if flag("running") and scenario != "blank":
            nodes += (
                '<node package="' + package + '" text="Hello from persistent PHP" bounds="[0,100][1080,160]" />'
                '<node package="' + package + '" text="Native taps: ' + str(taps()) + '" bounds="[24,200][1056,344]" />')
        print("<?xml version='1.0' encoding='UTF-8'?><hierarchy rotation=\\"0\\">" + nodes + "</hierarchy>")
    """
)

FAKE_PAM = textwrap.dedent(
    """\
    #!/usr/bin/env bash
    set -euo pipefail
    [[ "$*" == "mobile build . --benchmark --abi x86_64" ]]
    mkdir -p dist
    printf 'apk' >dist/community-gate-0.1.0-android-benchmark.apk
    (cd dist && sha256sum community-gate-0.1.0-android-benchmark.apk >community-gate-0.1.0-android-benchmark.apk.sha256)
    """
)

PNG_HEX = (
    "89504e470d0a1a0a0000000d49484452000000010000000108000000003a7e9b550000000a49444154"
    "789c636000000002000148afa4710000000049454e44ae426082"
)


class ReleaseJourneyTest(unittest.TestCase):
    """Runs release_mobile from the gate against the fake device above."""

    def run_release(self, scenario: str) -> tuple[subprocess.CompletedProcess[str], pathlib.Path]:
        work = pathlib.Path(tempfile.mkdtemp(prefix="pam-gate-test-"))
        self.addCleanup(subprocess.run, ["rm", "-rf", str(work)])
        bin_dir, state, project = work / "bin", work / "state", work / "root/mobile-app"
        for directory in (bin_dir, state, project):
            directory.mkdir(parents=True)
        (bin_dir / "adb").write_text(FAKE_ADB.replace("PNG_HEX", PNG_HEX))
        (bin_dir / "pam").write_text(FAKE_PAM)
        for tool in ("adb", "pam"):
            (bin_dir / tool).chmod(0o755)
        gate = (ROOT / "scripts/community-experience-gate.sh").read_text(encoding="utf-8")
        functions = gate.split('\ncase "${surface}" in\n', maxsplit=1)[0]
        (work / "gate-functions.sh").write_text(functions)
        env = dict(
            os.environ,
            PATH=f"{bin_dir}:{os.environ['PATH']}",
            PAM_BIN=str(bin_dir / "pam"),
            PAM_COMMUNITY_GATE_ROOT=str(work / "root"),
            PAM_COMMUNITY_GATE_TIMEOUT_SECONDS="8",
            PAM_COMMUNITY_GATE_TAP_TIMEOUT_SECONDS="12",
            FAKE_ADB_STATE=str(state),
            FAKE_SCENARIO=scenario,
        )
        # Sourced from outside scripts/, so point script_dir back at the helpers.
        script = (
            f'source {work / "gate-functions.sh"}; script_dir={ROOT / "scripts"}; '
            f'release_mobile {project} dev.pam.communitygate'
        )
        result = subprocess.run(
            ["bash", "-c", script], env=env, text=True, capture_output=True, timeout=120
        )
        return result, state

    def test_release_build_is_installed_opened_and_tapped(self) -> None:
        result, state = self.run_release("ok")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("release build proven for dev.pam.communitygate", result.stdout)
        self.assertEqual((state / "taps").read_text(), "1")
        calls = (state / "calls").read_text()
        self.assertIn("install -r ", calls)
        self.assertIn("shell am start -W -n dev.pam.communitygate/dev.pam.nativeapp.PamActivity", calls)
        # The crash buffer is cleared before launch, so an older crash of
        # another app never fails the journey.
        self.assertLess(calls.index("logcat -b crash -c"), calls.index("shell am start"))

    def test_crash_at_launch_fails(self) -> None:
        result, _ = self.run_release("crash")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("dev.pam.communitygate crashed", result.stderr)

    def test_release_bundle_without_the_app_fails(self) -> None:
        result, _ = self.run_release("blank")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("Android launch timed out for dev.pam.communitygate", result.stderr)

    def test_php_error_in_logcat_fails(self) -> None:
        result, _ = self.run_release("php-error")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("native runtime reported an error for dev.pam.communitygate", result.stderr)

    def test_tap_that_never_reaches_php_fails(self) -> None:
        result, _ = self.run_release("dead-button")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('never showed "Native taps: 1"', result.stderr)


if __name__ == "__main__":
    unittest.main()
