"""The ASan + UBSan build of the C core instruments pam's own code.

From 2026-12-05 the sanitizer switch of c/mk/stress.mk was a plain
`CFLAGS +=` after the `override CFLAGS +=` of c/mk/tls.mk and c/mk/h3.mk, so
GNU make dropped it: `make -C c asan` compiled every object with the release
flags and only linked the sanitizer runtimes. These tests pin the compile
line of that build and scripts/check-sanitizer-objects.sh, which the CI
sanitizer jobs run on c/build-asan.
"""

from __future__ import annotations

import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SANITIZERS = "-fsanitize=address,undefined,float-cast-overflow"


def compile_line(*make_args: str) -> str:
    """The recipe make would run for obj/request.o (nothing is built)."""
    build = "build-sanitizer-test"
    result = subprocess.run(
        ["make", "-C", str(ROOT / "c"), "-n", "-B", "--no-print-directory",
         f"BUILD={build}", "PHP_INCLUDE=/nonexistent", *make_args, f"{build}/obj/request.o"],
        capture_output=True,
        text=True,
        check=True,
    )
    lines = [line for line in result.stdout.splitlines() if "src/request.c" in line and " -c " in line]
    if len(lines) != 1:
        raise AssertionError(f"expected one compile line for src/request.c, got:\n{result.stdout}")
    return lines[0]


@unittest.skipUnless(shutil.which("make"), "needs GNU make")
class SanitizerCompileFlagsTest(unittest.TestCase):
    def test_sanitizer_build_compiles_with_the_sanitizers(self) -> None:
        line = compile_line("PAMC_SANITIZE=1")
        self.assertIn(SANITIZERS, line)
        self.assertIn("-fno-omit-frame-pointer", line)
        # -O1 comes after the default -O2, so it is the level that applies
        self.assertGreater(line.rindex("-O1"), line.index("-O2"))

    def test_command_line_cflags_keep_the_sanitizers(self) -> None:
        line = compile_line("PAMC_SANITIZE=1", "CFLAGS=-O2 -g")
        self.assertIn(SANITIZERS, line)

    def test_default_build_has_no_sanitizers(self) -> None:
        self.assertNotIn("-fsanitize", compile_line())

    def test_ci_sanitizer_jobs_check_the_objects(self) -> None:
        workflow = (ROOT / ".github/workflows/security.yml").read_text(encoding="utf-8")
        builds = workflow.count('make -C c -j"$(nproc)" asan')
        self.assertGreater(builds, 0)
        self.assertEqual(workflow.count("scripts/check-sanitizer-objects.sh c/build-asan"), builds)


@unittest.skipUnless(shutil.which("cc") and shutil.which("nm"), "needs a C compiler and nm")
class CheckSanitizerObjectsTest(unittest.TestCase):
    """scripts/check-sanitizer-objects.sh on build directories of real objects."""

    OBJECTS = ("request.o", "http1.o", "h2.o")

    def setUp(self) -> None:
        self.work = Path(tempfile.mkdtemp(prefix="sanitizer-objects-"))
        self.addCleanup(shutil.rmtree, self.work)
        self.source = self.work / "unit.c"
        # a load (ASan) and signed arithmetic (UBSan)
        self.source.write_text(
            "int unit(const int *values, int index, int factor)\n"
            "{ return values[index] * factor + index; }\n",
            encoding="utf-8",
        )

    def build_dir(self, flags: dict[str, list[str]] | list[str]) -> Path:
        build = self.work / "build-asan"
        (build / "obj").mkdir(parents=True, exist_ok=True)
        for name in self.OBJECTS:
            object_flags = flags.get(name, []) if isinstance(flags, dict) else flags
            if object_flags is None:
                continue
            subprocess.run(
                ["cc", "-O1", "-c", str(self.source), "-o", str(build / "obj" / name), *object_flags],
                check=True,
            )
        return build

    def check(self, build: Path) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            [str(ROOT / "scripts/check-sanitizer-objects.sh"), str(build)],
            capture_output=True,
            text=True,
        )

    def test_instrumented_objects_pass(self) -> None:
        result = self.check(self.build_dir([SANITIZERS]))
        self.assertEqual(result.returncode, 0, result.stderr)
        for name in self.OBJECTS:
            self.assertRegex(result.stdout, rf"obj/{name}: [1-9]\d* ASan report and [1-9]\d* UBSan handler symbols")

    def test_release_flag_objects_are_refused(self) -> None:
        result = self.check(self.build_dir([]))
        self.assertEqual(result.returncode, 70)
        for name in self.OBJECTS:
            self.assertIn(f"obj/{name} has no AddressSanitizer checks", result.stderr)
            self.assertIn(f"obj/{name} has no UndefinedBehaviorSanitizer checks", result.stderr)

    def test_one_sanitizer_alone_is_refused(self) -> None:
        build = self.build_dir({
            "request.o": [SANITIZERS],
            "http1.o": ["-fsanitize=address"],
            "h2.o": ["-fsanitize=undefined"],
        })
        result = self.check(build)
        self.assertEqual(result.returncode, 70)
        self.assertNotIn("request.o has no", result.stderr)
        self.assertIn("http1.o has no UndefinedBehaviorSanitizer checks", result.stderr)
        self.assertNotIn("http1.o has no AddressSanitizer", result.stderr)
        self.assertIn("h2.o has no AddressSanitizer checks", result.stderr)
        self.assertNotIn("h2.o has no UndefinedBehaviorSanitizer", result.stderr)

    def test_missing_object_is_refused(self) -> None:
        build = self.build_dir({"request.o": [SANITIZERS], "http1.o": [SANITIZERS], "h2.o": None})
        result = self.check(build)
        self.assertEqual(result.returncode, 70)
        self.assertIn("obj/h2.o is missing", result.stderr)

    def test_usage(self) -> None:
        result = subprocess.run(
            [str(ROOT / "scripts/check-sanitizer-objects.sh")], capture_output=True, text=True
        )
        self.assertEqual(result.returncode, 64)
        self.assertIn("Usage: check-sanitizer-objects.sh <build-dir>", result.stderr)


if __name__ == "__main__":
    unittest.main()
