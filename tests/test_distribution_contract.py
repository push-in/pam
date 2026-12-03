import json
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


class DistributionContractTest(unittest.TestCase):
    def test_schema_and_executable_verifier_keep_the_same_integer_contract(self) -> None:
        schema = json.loads(
            (ROOT / "docs/schemas/distribution-evidence.schema.json").read_text(
                encoding="utf-8"
            )
        )
        desktop_schema = json.loads(
            (ROOT / "docs/schemas/desktop-platform-verification.schema.json").read_text(
                encoding="utf-8"
            )
        )
        source = (ROOT / "c/cli/src/Ship/Distribution.php").read_text(encoding="utf-8")

        self.assertEqual(schema["properties"]["schemaVersion"]["const"], 1)
        self.assertEqual(schema["properties"]["surfaceCode"]["enum"], [1, 2, 3])
        self.assertEqual(schema["properties"]["platformCode"]["enum"], [1, 2, 3, 4, 5])
        self.assertEqual(schema["properties"]["architectureCode"]["enum"], [1, 2])
        self.assertEqual(schema["properties"]["packageCode"]["enum"], list(range(1, 11)))
        self.assertEqual(
            schema["$defs"]["check"]["properties"]["checkCode"]["enum"],
            list(range(1, 8)),
        )
        self.assertEqual(
            schema["$defs"]["check"]["properties"]["resultCode"]["const"],
            1,
        )
        self.assertIn("signingPublicKey", schema["required"])
        self.assertIn("manifestSignature", schema["required"])
        self.assertIn("baselineArtifact", schema["required"])
        self.assertIn("provenanceInventory", schema["required"])
        self.assertEqual(schema["properties"]["issuedAtUnix"]["minimum"], 1)
        self.assertEqual(schema["properties"]["expiresAtUnix"]["minimum"], 2)
        self.assertEqual(desktop_schema["properties"]["surfaceCode"]["const"], 3)
        self.assertEqual(
            desktop_schema["properties"]["signatureKindCode"]["enum"], [1, 2, 3]
        )
        self.assertEqual(
            desktop_schema["properties"]["notarizationResultCode"]["enum"], [1, 2]
        )
        for proof in [
            "publisherCertificate",
            "signatureProof",
            "sandboxProof",
            "updateRecoveryProof",
        ]:
            self.assertIn(proof, desktop_schema["required"])
        # serde `deny_unknown_fields`: the strict PHP decoder rejects any key
        # outside the struct schema.
        self.assertIn(
            'throw new \\UnexpectedValueException("unknown field `{$key}`, " '
            ". self::expectedFields(array_keys($schema)));",
            source,
        )
        # Rust integer enums are PHP class constants whose values must match
        # the published schema enums one to one.
        enums = {
            "SURFACE": (
                ["RUNTIME", "NATIVE", "DESKTOP"],
                schema["properties"]["surfaceCode"]["enum"],
            ),
            "PLATFORM": (
                ["LINUX", "MACOS", "WINDOWS", "ANDROID", "IOS"],
                schema["properties"]["platformCode"]["enum"],
            ),
            "PACKAGE": (
                ["ARCHIVE", "DEB", "RPM", "APPIMAGE", "DMG", "PKG", "MSI", "NSIS", "AAB", "IPA"],
                schema["properties"]["packageCode"]["enum"],
            ),
            "SIGNATURE": (
                ["APPLE_DEVELOPER_ID", "WINDOWS_AUTHENTICODE", "LINUX_PACKAGE"],
                desktop_schema["properties"]["signatureKindCode"]["enum"],
            ),
            "NOTARIZATION": (
                ["PASSED", "NOT_APPLICABLE"],
                desktop_schema["properties"]["notarizationResultCode"]["enum"],
            ),
        }
        for prefix, (names, codes) in enums.items():
            self.assertEqual(len(names), len(codes), prefix)
            for name, code in zip(names, codes):
                self.assertIn(f"private const {prefix}_{name} = {code};", source)
        self.assertIn("'surfaceCode must be Runtime (1), Native (2), or Desktop (3)'", source)
        self.assertIn("'platformCode must be between 1 and 5'", source)
        self.assertIn("'architectureCode must be x86_64 (1) or arm64 (2)'", source)
        self.assertIn("'packageCode must be between 1 and 10'", source)
        self.assertIn(
            "'checks must contain every checkCode from 1 through 7 exactly once'", source
        )
        self.assertIn("private const RESULT_PASSED = 1;", source)
        # ed25519-dalek `verify_strict`: libsodium's detached verification
        # rejects non-canonical signatures and small-order keys, after the
        # key is proven to be a curve point and both encodings are canonical.
        self.assertIn("sodium_crypto_sign_ed25519_pk_to_curve25519($publicKey);", source)
        self.assertIn(
            "if (!sodium_crypto_sign_verify_detached($signature, $payload, $publicKey)) {",
            source,
        )
        self.assertIn("base64_encode($publicKey) !== $evidence['signingPublicKey']", source)
        self.assertIn(
            "public static function sign(string $draftPath, string $keyPath, string $outputPath): void",
            source,
        )
        self.assertIn("$signature = sodium_crypto_sign_detached($payload, $secretKey);", source)
        self.assertIn("public const MAX_MANIFEST_BYTES = 256 * 1024;", source)
        self.assertIn("public const MAX_INVENTORY_BYTES = 16 * 1024 * 1024;", source)
        self.assertIn(
            "private const UPDATE_MAX_VALIDITY_SECONDS = 31 * 24 * 60 * 60;", source
        )
        self.assertIn("private const UPDATE_CLOCK_SKEW_SECONDS = 5 * 60;", source)
        # Rust `Component::Normal` only: `.`/`..` and non-portable components
        # are refused in every evidence path.
        self.assertIn("if ($component === '.' || $component === '..'", source)
        self.assertIn('"{$label} path must be a portable canonical relative path"', source)
        self.assertIn("platformVerificationSha256", source)
        self.assertIn(
            "private static function verifyDesktopPlatformEvidence(string $root, array $evidence): void",
            source,
        )

    def test_ci_and_documentation_expose_the_contract(self) -> None:
        workflow = (ROOT / ".github/workflows/ci.yml").read_text(encoding="utf-8")
        catalog = (ROOT / "c/cli/src/Catalog.php").read_text(encoding="utf-8")
        guide = (ROOT / "docs/distribution-evidence.md").read_text(encoding="utf-8")

        self.assertIn("docs/schemas/distribution-evidence.schema.json", workflow)
        self.assertIn("docs/schemas/desktop-platform-verification.schema.json", workflow)
        self.assertIn("tests.test_distribution_contract", workflow)
        self.assertIn("'distribution:verify' => [", catalog)
        self.assertIn("'distribution:sign' => [", catalog)
        self.assertIn("strict Ed25519 verification", guide)
        self.assertIn("rejects", guide)
        self.assertIn("at most 8 GiB", guide)
        self.assertIn("checkCode: 6", guide)
        self.assertIn("platformVerification", guide)
        self.assertIn("can no longer stand in for", guide.replace("\n", " "))


if __name__ == "__main__":
    unittest.main()
