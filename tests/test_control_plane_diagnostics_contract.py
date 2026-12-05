import json
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class ControlPlaneDiagnosticsContractTest(unittest.TestCase):
    def test_schema_runtime_cli_and_docs_stay_aligned(self) -> None:
        diagnostics = json.loads(
            (ROOT / "docs/schemas/control-plane-diagnostics.schema.json").read_text(
                encoding="utf-8"
            )
        )
        health = json.loads(
            (ROOT / "docs/schemas/control-plane-health.schema.json").read_text(
                encoding="utf-8"
            )
        )
        top = json.loads(
            (ROOT / "docs/schemas/top-sample.schema.json").read_text(encoding="utf-8")
        )
        # The C core: control_plane.c serves, control_render.c renders.
        control = "".join(
            (ROOT / name).read_text(encoding="utf-8")
            for name in ("c/src/control_plane.c", "c/src/control_render.c")
        )
        control_h = (ROOT / "c/src/control.h").read_text(encoding="utf-8")
        start = (ROOT / "c/src/start.c").read_text(encoding="utf-8")
        commands = (ROOT / "c/src/cli_native_cmds.c").read_text(encoding="utf-8")
        docs = (ROOT / "docs/production.md").read_text(encoding="utf-8")

        self.assertEqual(diagnostics["properties"]["schemaVersion"]["const"], 1)
        self.assertEqual(diagnostics["properties"]["surfaceCode"]["const"], 1)
        self.assertEqual(diagnostics["properties"]["resultCode"]["enum"], [1, 2])
        self.assertEqual(health["properties"]["schemaVersion"]["const"], 1)
        self.assertEqual(health["properties"]["surfaceCode"]["const"], 1)
        self.assertEqual(health["properties"]["resultCode"]["enum"], [1, 2])
        self.assertEqual(
            health["$defs"]["worker"]["properties"]["state"]["enum"],
            [1, 2, 3, 4],
        )
        self.assertEqual(
            diagnostics["$defs"]["worker"]["properties"]["lifecycleCode"]["enum"],
            [1, 2, 3, 4],
        )
        self.assertEqual(top["properties"]["resultCode"]["enum"], [1, 2])
        self.assertEqual(
            diagnostics["$defs"]["worker"]["properties"]["resultCode"]["enum"],
            [1, 2],
        )
        self.assertEqual(top["properties"]["diagnostics"]["$ref"], "control-plane-diagnostics.schema.json")
        self.assertIn('"/diagnostics"', control)
        self.assertIn('WWW-Authenticate: Bearer realm=\\"pam-control-plane\\"', control)
        self.assertIn("pamc_admin_token_matches", control)
        self.assertIn("SHA256(data, length, out)", control)
        self.assertIn('unsetenv("PAM_ADMIN_TOKEN")', start)
        self.assertIn('unsetenv("PAM_ADMIN_TOKEN_FILE")', start)
        self.assertIn('"PAM_ADMIN_TOKEN_FILE"', control)
        self.assertIn("CP_STARTING = 1", control_h)
        self.assertIn('json ? "diagnostics" : "metrics"', commands)
        self.assertIn('"--json"', commands)
        self.assertIn("pam-top.ndjson", docs)


if __name__ == "__main__":
    unittest.main()
