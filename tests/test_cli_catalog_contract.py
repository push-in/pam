import json
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class CliCatalogContractTest(unittest.TestCase):
    def test_schema_and_runtime_authority_stay_aligned(self) -> None:
        schema_path = ROOT / "docs/schemas/cli-catalog.schema.json"
        compatibility_schema_path = ROOT / "docs/schemas/cli-catalog-compatibility.schema.json"
        baseline_path = ROOT / "docs/contracts/cli-catalog-v1.json"
        schema = json.loads(schema_path.read_text(encoding="utf-8"))
        compatibility_schema = json.loads(compatibility_schema_path.read_text(encoding="utf-8"))
        baseline = json.loads(baseline_path.read_text(encoding="utf-8"))
        # The C binary serves `catalog --schema|--compat-schema` from
        # share/pam/cli/schemas (cli_text.c fast path) and the PHP tooling
        # (CatalogCommand.php) reads the same files: they replace the Rust
        # include_str! embedding and must stay byte-identical to the
        # published docs/schemas copies.
        catalog = (ROOT / "c/cli/src/Catalog.php").read_text(encoding="utf-8")
        command = (ROOT / "c/cli/src/Command/CatalogCommand.php").read_text(encoding="utf-8")
        cli_text = (ROOT / "c/src/cli_text.c").read_text(encoding="utf-8")
        docs = (ROOT / "docs/cli.md").read_text(encoding="utf-8")
        workflow = (ROOT / ".github/workflows/ci.yml").read_text(encoding="utf-8")
        for name in ["cli-catalog.schema.json", "cli-catalog-compatibility.schema.json"]:
            self.assertEqual(
                (ROOT / "c/cli/schemas" / name).read_bytes(),
                (ROOT / "docs/schemas" / name).read_bytes(),
                name,
            )
            self.assertIn(f"Paths::cliRoot() . '/schemas/{name}'", command)
        self.assertIn('schema = "cli-catalog.schema.json";', cli_text)
        self.assertIn('schema = "cli-catalog-compatibility.schema.json";', cli_text)
        self.assertEqual(
            compatibility_schema["$defs"]["change"]["properties"]["changeCode"]["enum"],
            [1, 2, 3],
        )
        self.assertEqual(baseline["schemaVersion"], 1)
        self.assertGreater(len(baseline["commands"]), 0)
        self.assertEqual(
            len({command["name"] for command in baseline["commands"]}),
            len(baseline["commands"]),
        )
        self.assertIn("if ($args === ['--schema']) {", command)
        self.assertIn('strcmp(argument, "--schema") == 0', cli_text)
        self.assertIn("($args[0] ?? null) === '--validate'", command)
        self.assertIn("pam catalog --schema", docs)
        self.assertIn("Produce and consume portable CLI catalog evidence", workflow)
        self.assertIn("./c/build/bin/pam catalog --validate", workflow)
        self.assertIn("./c/build/bin/pam catalog --compat", workflow)
        self.assertIn("docs/contracts/cli-catalog-v1.json", workflow)
        self.assertIn("pam-cli-catalog-contract-${{ github.sha }}", workflow)
        self.assertEqual(
            schema["$defs"]["command"]["properties"]["groupCode"]["enum"],
            list(range(1, 10)),
        )
        groups = next(
            line for line in catalog.splitlines() if "public const GROUPS = [" in line
        )
        for code, variant in enumerate(
            [
                "Project",
                "Develop",
                "Generate",
                "Ecosystem",
                "Quality",
                "Ship",
                "Runtime",
                "Observe",
                "Advanced",
            ],
            start=1,
        ):
            self.assertIn(f"{code} => '{variant}'", groups)


if __name__ == "__main__":
    unittest.main()
