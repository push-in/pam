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


# Classes PHP resolves without an import (the snippets' own `self` and friends too).
BUILTIN_CLASSES = {
    "self", "static", "parent", "Closure", "DateTimeImmutable", "DateTimeInterface",
    "DateInterval", "Exception", "RuntimeException", "InvalidArgumentException",
    "LogicException", "Throwable", "PDO", "ArrayObject", "SplObjectStorage", "WeakMap",
    "stdClass", "Generator", "Fiber", "Stringable", "JsonSerializable", "Countable",
}


def php_blocks(markdown: str) -> list[str]:
    return re.findall(r"```php\n(.*?)```", markdown, re.S)


def imported_names(code: str) -> set[str]:
    """Short names a PHP snippet imports: `use A\\B;`, `use A\\B as C;`, `use A\\{B, C as D};`."""
    names: set[str] = set()
    for statement in re.findall(r"^\s*use\s+(?!function\b|const\b)([^;]+);", code, re.M):
        group = re.fullmatch(r"([\w\\]+)\\\{([^}]*)\}", statement.strip())
        members = [part.strip() for part in group.group(2).split(",")] if group else [statement.strip()]
        for member in filter(None, members):
            alias = re.search(r"\bas\s+(\w+)$", member)
            names.add(alias.group(1) if alias else member.split("\\")[-1].strip())
    return names


def unimported_classes(code: str) -> set[str]:
    """Unqualified classes a snippet instantiates or calls statically without importing or declaring them."""
    declared = set(re.findall(r"\b(?:class|interface|trait|enum)\s+(\w+)", code))
    used = set(re.findall(r"(?<![\\\w$>:])new\s+([A-Z]\w*)", code))
    used |= set(re.findall(r"(?<![\\\w$>:])([A-Z]\w*)::", code))
    return used - imported_names(code) - declared - BUILTIN_CLASSES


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

    def test_start_here_snippets_import_every_class_they_use(self) -> None:
        # A copied "Start here" whose class has no `use` dies at boot with
        # `Class "DebugPanel" not found` in every worker (push-in/pam-team#705).
        for manifest_path in PACKAGES:
            readme = (manifest_path.parent / "README.md").read_text(encoding="utf-8")
            snippets = "\n".join(php_blocks(section(readme, "Start here")))
            with self.subTest(package=manifest_path.parent.name):
                self.assertEqual(set(), unimported_classes(snippets))

    def test_the_import_check_sees_what_a_reader_would_miss(self) -> None:
        self.assertEqual({"DebugPanel"}, unimported_classes("DebugPanel::register($app);"))
        self.assertEqual({"RedisPool"}, unimported_classes("$pool = new RedisPool($config);"))
        self.assertEqual(set(), unimported_classes("use Nimbus\\Profiler\\DebugPanel;\nDebugPanel::register($app);"))
        self.assertEqual(
            set(),
            unimported_classes("use Nimbus\\Cache\\{Repository, RedisCacheStore as Store};\nnew Repository(new Store($p));"),
        )
        self.assertEqual(set(), unimported_classes("final class PostController {}\nnew PostController();"))
        self.assertEqual(set(), unimported_classes("$x = new \\Nimbus\\Admin\\Admin(); self::boot(); $a->Foo::bar;"))


if __name__ == "__main__":
    unittest.main()
