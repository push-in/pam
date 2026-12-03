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
        start = (ROOT / "c/src/start.c").read_text(encoding="utf-8")
        control = (ROOT / "c/cli/src/Ops/ControlPlane.php").read_text(encoding="utf-8")
        admin_auth = (ROOT / "c/cli/src/Ops/AdminAuth.php").read_text(encoding="utf-8")
        top_command = (ROOT / "c/cli/src/Command/Top.php").read_text(encoding="utf-8")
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
        # The C core does not serve the control plane yet: `pam start`
        # refuses --admin-address outright, so there is no `/diagnostics`
        # route, no `WWW-Authenticate: Bearer realm="pam-control-plane"`
        # challenge and no SHA-256 constant-time token comparison to assert
        # (the Rust src/control_plane.rs server has no C/PHP port). Pin the
        # refusal instead: whoever implements --admin-address must restore
        # the route, challenge and digest-comparison assertions here.
        self.assertIn(
            '"%s is not available in the C core yet",\n'
            '                           opts.admin_address != NULL ? "--admin-address" : "--ingress-address"',
            start,
        )
        # Workers never inherit the admin credential (Rust cluster.rs
        # `.env_remove(ADMIN_TOKEN_ENV)` / `.env_remove(ADMIN_TOKEN_FILE_ENV)`):
        # the master drops both before forking.
        self.assertIn(
            'unsetenv("PAM_ADMIN_TOKEN");\n    unsetenv("PAM_ADMIN_TOKEN_FILE");\n    int status = run_master();',
            start,
        )
        self.assertIn('getenv("PAM_ADMIN_TOKEN_FILE")', start)
        self.assertIn("public const TOKEN_FILE_ENV = 'PAM_ADMIN_TOKEN_FILE';", admin_auth)
        # No C/PHP producer of worker lifecycle codes exists (Rust
        # worker_state.rs `Starting = 1`); the consumer enforces the same
        # 1 (Starting) .. 4 (Draining) range the schemas publish.
        self.assertIn(
            "if ($worker['lifecycleCode'] < 1 || $worker['lifecycleCode'] > 4) {", control
        )
        self.assertIn("'/' . ($json ? 'diagnostics' : 'metrics')", top_command)
        self.assertIn("->withOptionalBearerFromEnvironment();", top_command)
        self.assertIn("ControlPlane::parseDiagnostics($body)", top_command)
        self.assertIn("if ($option === '--json') {", top_command)
        self.assertIn("pam-top.ndjson", docs)


if __name__ == "__main__":
    unittest.main()
