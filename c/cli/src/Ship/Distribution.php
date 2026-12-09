<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

/**
 * Signed clean-host distribution evidence (port of src/distribution.rs).
 *
 * Manifests are Ed25519-signed over the compact, key-sorted JSON of the
 * document without `manifestSignature` (what serde_json produces for a
 * `Value`), so PHP (sodium) and Rust (ed25519-dalek) signatures and
 * manifests are byte-identical.
 */
final class Distribution
{
    public const MAX_MANIFEST_BYTES = 256 * 1024;
    public const MAX_ARTIFACT_BYTES = 8 * 1024 * 1024 * 1024;
    public const MAX_INVENTORY_BYTES = 16 * 1024 * 1024;
    private const UPDATE_MAX_VALIDITY_SECONDS = 31 * 24 * 60 * 60;
    private const UPDATE_CLOCK_SKEW_SECONDS = 5 * 60;

    private const SURFACE_RUNTIME = 1;
    private const SURFACE_NATIVE = 2;
    private const SURFACE_DESKTOP = 3;

    private const PLATFORM_LINUX = 1;
    private const PLATFORM_MACOS = 2;
    private const PLATFORM_WINDOWS = 3;
    private const PLATFORM_ANDROID = 4;
    private const PLATFORM_IOS = 5;

    private const PACKAGE_ARCHIVE = 1;
    private const PACKAGE_DEB = 2;
    private const PACKAGE_RPM = 3;
    private const PACKAGE_APPIMAGE = 4;
    private const PACKAGE_DMG = 5;
    private const PACKAGE_PKG = 6;
    private const PACKAGE_MSI = 7;
    private const PACKAGE_NSIS = 8;
    private const PACKAGE_AAB = 9;
    private const PACKAGE_IPA = 10;

    private const RESULT_PASSED = 1;

    private const SIGNATURE_APPLE_DEVELOPER_ID = 1;
    private const SIGNATURE_WINDOWS_AUTHENTICODE = 2;
    private const SIGNATURE_LINUX_PACKAGE = 3;

    private const NOTARIZATION_PASSED = 1;
    private const NOTARIZATION_NOT_APPLICABLE = 2;

    /** Field schemas (declaration order, as the Rust structs). */
    private const EVIDENCE_FILE = ['path' => 'string', 'sha256' => 'string', 'bytes' => 'u64'];
    private const EVIDENCE_CHECK = ['checkCode' => 'u8', 'resultCode' => 'u8', 'durationMillis' => 'u64'];
    private const DISTRIBUTION_EVIDENCE = [
        'schemaVersion' => 'u8',
        'releaseVersion' => '?string',
        'issuedAtUnix' => '?u64',
        'expiresAtUnix' => '?u64',
        'surfaceCode' => 'u8',
        'platformCode' => 'u8',
        'architectureCode' => 'u8',
        'packageCode' => 'u8',
        'revision' => 'string',
        'baselineRevision' => 'string',
        'hostImage' => 'string',
        'generatedAtUnixMs' => 'u64',
        'artifact' => 'file',
        'baselineArtifact' => 'file',
        'dependencyInventory' => 'file',
        'provenanceInventory' => 'file',
        'platformVerification' => '?file',
        'installedBytes' => 'u64',
        'launchMillis' => 'u64',
        'firstSuccessMillis' => 'u64',
        'signingIdentitySha256' => 'string',
        'signingPublicKey' => 'string',
        'manifestSignature' => 'string',
        'checks' => 'checks',
    ];
    private const DESKTOP_PLATFORM_VERIFICATION = [
        'schemaVersion' => 'u8',
        'surfaceCode' => 'u8',
        'platformCode' => 'u8',
        'packageCode' => 'u8',
        'signatureKindCode' => 'u8',
        'signatureResultCode' => 'u8',
        'notarizationResultCode' => 'u8',
        'sandboxResultCode' => 'u8',
        'updateRecoveryResultCode' => 'u8',
        'publisherIdentitySha256' => 'string',
        'publisherCertificate' => 'file',
        'artifactSha256' => 'string',
        'verifiedAtUnix' => 'u64',
        'signatureProof' => 'file',
        'notarizationProof' => '?file',
        'sandboxProof' => 'file',
        'updateRecoveryProof' => 'file',
    ];

    // ---- desktop-report --------------------------------------------------

    /**
     * `pam distribution:desktop-report`: writes a Desktop platform
     * verification report and returns its path.
     *
     * @param list<string> $arguments
     */
    public static function desktopReport(array $arguments): string
    {
        $paths = [
            '--artifact' => null,
            '--publisher-certificate' => null,
            '--signature-proof' => null,
            '--notarization-proof' => null,
            '--sandbox-proof' => null,
            '--update-recovery-proof' => null,
            '--output' => null,
        ];
        $platformCode = null;
        $packageCode = null;
        for ($index = 0; $index < count($arguments); $index += 2) {
            $option = $arguments[$index];
            if (!array_key_exists($index + 1, $arguments)) {
                throw Runtime::fail("{$option} requires a value");
            }
            $value = $arguments[$index + 1];
            if ($option === '--platform-code') {
                $platformCode = self::parseU8Argument($value, '--platform-code');
                continue;
            }
            if ($option === '--package-code') {
                $packageCode = self::parseU8Argument($value, '--package-code');
                continue;
            }
            if (!array_key_exists($option, $paths)) {
                throw Runtime::fail("unknown desktop-report option: {$option}");
            }
            if ($paths[$option] !== null) {
                throw Runtime::fail("{$option} may be provided only once");
            }
            $paths[$option] = $value;
        }
        $output = $paths['--output'] ?? throw Runtime::fail('desktop-report requires --output');
        if (Files::lstat($output) !== null) {
            throw Runtime::fail("refusing to overwrite Desktop platform report: {$output}");
        }
        $root = self::parent($output);
        $artifactPath = $paths['--artifact'] ?? throw Runtime::fail('desktop-report requires --artifact');
        $artifact = self::evidenceForPath($root, $artifactPath, self::MAX_ARTIFACT_BYTES, 'Desktop installer');
        $certificatePath = $paths['--publisher-certificate']
            ?? throw Runtime::fail('desktop-report requires --publisher-certificate');
        $certificate = self::evidenceForPath($root, $certificatePath, self::MAX_MANIFEST_BYTES, 'publisher certificate');
        $signatureProof = self::reportProof($root, $paths['--signature-proof'], '--signature-proof');
        $sandboxProof = self::reportProof($root, $paths['--sandbox-proof'], '--sandbox-proof');
        $updateRecoveryProof = self::reportProof($root, $paths['--update-recovery-proof'], '--update-recovery-proof');
        $platform = self::parsePlatform($platformCode ?? throw Runtime::fail('desktop-report requires --platform-code'));
        $package = self::parsePackage($packageCode ?? throw Runtime::fail('desktop-report requires --package-code'));
        if ($platform === self::PLATFORM_LINUX && in_array($package, [self::PACKAGE_DEB, self::PACKAGE_RPM, self::PACKAGE_APPIMAGE], true)) {
            [$signatureKind, $notarization] = [self::SIGNATURE_LINUX_PACKAGE, self::NOTARIZATION_NOT_APPLICABLE];
        } elseif ($platform === self::PLATFORM_MACOS && in_array($package, [self::PACKAGE_DMG, self::PACKAGE_PKG], true)) {
            [$signatureKind, $notarization] = [self::SIGNATURE_APPLE_DEVELOPER_ID, self::NOTARIZATION_PASSED];
        } elseif ($platform === self::PLATFORM_WINDOWS && in_array($package, [self::PACKAGE_MSI, self::PACKAGE_NSIS], true)) {
            [$signatureKind, $notarization] = [self::SIGNATURE_WINDOWS_AUTHENTICODE, self::NOTARIZATION_NOT_APPLICABLE];
        } else {
            throw Runtime::fail('desktop-report requires a native installer packageCode');
        }
        if ($platform === self::PLATFORM_MACOS) {
            $notarizationProof = self::reportProof($root, $paths['--notarization-proof'], '--notarization-proof');
        } elseif ($paths['--notarization-proof'] !== null) {
            throw Runtime::fail('--notarization-proof is valid only for macOS');
        } else {
            $notarizationProof = null;
        }
        $report = [
            'schemaVersion' => 1,
            'surfaceCode' => self::SURFACE_DESKTOP,
            'platformCode' => $platform,
            'packageCode' => $package,
            'signatureKindCode' => $signatureKind,
            'signatureResultCode' => self::RESULT_PASSED,
            'notarizationResultCode' => $notarization,
            'sandboxResultCode' => self::RESULT_PASSED,
            'updateRecoveryResultCode' => self::RESULT_PASSED,
            'publisherIdentitySha256' => $certificate['sha256'],
            'publisherCertificate' => $certificate,
            'artifactSha256' => $artifact['sha256'],
            'verifiedAtUnix' => time(),
            'signatureProof' => $signatureProof,
            'notarizationProof' => $notarizationProof,
            'sandboxProof' => $sandboxProof,
            'updateRecoveryProof' => $updateRecoveryProof,
        ];
        $bytes = Json::encode($report);
        if (strlen($bytes) > self::MAX_MANIFEST_BYTES) {
            throw Runtime::fail('Desktop platform report exceeds 256 KiB');
        }
        Files::writeNew($output, $bytes . "\n", self::format("cannot create {$output}: ") . '%s', self::format("cannot write {$output}: ") . '%s');
        return $output;
    }

    private static function parseU8Argument(string $value, string $option): int
    {
        // Rust `u8::from_str`: optional `+`, decimal digits, at most 255.
        if (preg_match('/^\+?0*([0-9]{1,3})$/', $value, $match) !== 1 || (int) $match[1] > 255) {
            throw Runtime::fail("{$option} requires an integer between 1 and 255");
        }
        return (int) $match[1];
    }

    /** @return array{path: string, sha256: string, bytes: int} */
    private static function reportProof(string $root, ?string $path, string $option): array
    {
        if ($path === null) {
            throw Runtime::fail("desktop-report requires {$option}");
        }
        return self::evidenceForPath($root, $path, self::MAX_INVENTORY_BYTES, $option);
    }

    /** @return array{path: string, sha256: string, bytes: int} */
    private static function evidenceForPath(string $root, string $path, int $limit, string $label): array
    {
        $relative = self::stripPrefix($path, $root);
        if ($relative === null) {
            throw Runtime::fail("{$label} must be inside the Desktop report directory");
        }
        if (preg_match('//u', $relative) !== 1) {
            throw Runtime::fail("{$label} path must be UTF-8");
        }
        self::validateRelativePath($relative, $label);
        $stat = Files::lstat($path);
        if ($stat === null) {
            throw Runtime::fail("cannot inspect {$label} {$path}: " . Runtime::osError($path));
        }
        if (Files::isSymlink($stat) || !Files::isRegular($stat) || $stat['size'] === 0) {
            throw Runtime::fail("{$label} must be a non-empty regular, non-symlink file");
        }
        if ($stat['size'] > $limit) {
            throw Runtime::fail("{$label} exceeds its {$limit}-byte limit");
        }
        $sha256 = self::hashFile($path, $limit);
        $after = Files::lstat($path);
        if ($after === null || Files::isSymlink($after) || !Files::isRegular($after)
            || $after['size'] !== $stat['size'] || $after['mtime'] !== $stat['mtime']) {
            throw Runtime::fail("{$label} changed while it was hashed");
        }
        return ['path' => $relative, 'sha256' => $sha256, 'bytes' => $stat['size']];
    }

    // ---- self-update authorization ---------------------------------------

    /**
     * Port of `authorize_update_manifest_at`: validates a signed update
     * manifest against the pinned identities and the expected target.
     *
     * @param list<string> $pinnedIdentities
     * @return array{sha256: string, bytes: int}
     */
    public static function authorizeUpdate(
        string $source,
        array $pinnedIdentities,
        string $expectedReleaseVersion,
        int $platformCode,
        int $architectureCode,
        ?int $freshnessTimeUnix,
    ): array {
        if ($source === '' || strlen($source) > self::MAX_MANIFEST_BYTES) {
            throw Runtime::fail('update manifest must contain at most 256 KiB');
        }
        if ($pinnedIdentities === [] || count($pinnedIdentities) > 2) {
            throw Runtime::fail('update authority must pin one or two signing identities');
        }
        foreach ($pinnedIdentities as $identity) {
            self::validateSha256((string) $identity, 'pinned update signing identity');
        }
        if (count($pinnedIdentities) === 2 && $pinnedIdentities[0] === $pinnedIdentities[1]) {
            throw Runtime::fail('pinned update signing identities must be distinct');
        }
        $evidence = self::decodeEvidence($source, 'invalid update manifest JSON: ');
        self::validateContract($evidence);
        self::verifyManifestSignature($source, $evidence);
        $releaseVersion = $evidence['releaseVersion']
            ?? throw Runtime::fail('update manifest is missing its signed releaseVersion');
        if (!Semver::validRelease($releaseVersion) || $releaseVersion !== $expectedReleaseVersion) {
            throw Runtime::fail('update manifest releaseVersion does not match the requested release');
        }
        if ($freshnessTimeUnix !== null) {
            self::validateUpdateFreshness($evidence, $freshnessTimeUnix);
        }
        if (!in_array($evidence['signingIdentitySha256'], $pinnedIdentities, true)) {
            throw Runtime::fail('update manifest was not signed by the pinned PAM authority');
        }
        if ($evidence['surfaceCode'] !== self::SURFACE_RUNTIME
            || $evidence['packageCode'] !== self::PACKAGE_ARCHIVE
            || $evidence['platformCode'] !== $platformCode
            || $evidence['architectureCode'] !== $architectureCode) {
            throw Runtime::fail('update manifest does not authorize this runtime target');
        }
        if ($evidence['artifact']['path'] !== 'files/candidate.tar.gz') {
            throw Runtime::fail('update manifest artifact path is not the certified candidate');
        }
        self::validateEvidenceFile($evidence['artifact'], self::MAX_ARTIFACT_BYTES, 'artifact');
        return ['sha256' => $evidence['artifact']['sha256'], 'bytes' => $evidence['artifact']['bytes']];
    }

    private static function validateUpdateFreshness(array $evidence, int $now): void
    {
        $issued = $evidence['issuedAtUnix']
            ?? throw Runtime::fail('automatically discovered update is missing signed issuedAtUnix');
        $expires = $evidence['expiresAtUnix']
            ?? throw Runtime::fail('automatically discovered update is missing signed expiresAtUnix');
        if ($issued === 0 || $expires <= $issued || $expires - $issued > self::UPDATE_MAX_VALIDITY_SECONDS) {
            throw Runtime::fail('signed update freshness window is invalid or exceeds 31 days');
        }
        if ($issued > $now + self::UPDATE_CLOCK_SKEW_SECONDS) {
            throw Runtime::fail('signed update was issued too far in the future');
        }
        if ($expires <= $now) {
            throw Runtime::fail('signed update freshness window has expired');
        }
    }

    // ---- verify ----------------------------------------------------------

    /**
     * `pam distribution:verify`: the verification result, with the keys in
     * serde_json `Value` (sorted) order.
     *
     * @return array<string, mixed>
     */
    public static function verify(string $manifestPath): array
    {
        $source = self::readRegular($manifestPath, self::MAX_MANIFEST_BYTES, 'manifest');
        $manifestSha256 = hash('sha256', $source);
        $evidence = self::decodeEvidence($source, 'invalid distribution evidence JSON: ');
        self::validateContract($evidence);
        self::verifyManifestSignature($source, $evidence);
        self::verifyEvidenceFiles(self::parent($manifestPath), $evidence);
        $result = [
            'schemaVersion' => 1,
            'resultCode' => self::RESULT_PASSED,
            'surfaceCode' => $evidence['surfaceCode'],
            'platformCode' => $evidence['platformCode'],
            'architectureCode' => $evidence['architectureCode'],
            'packageCode' => $evidence['packageCode'],
            'revision' => $evidence['revision'],
            'manifestSha256' => $manifestSha256,
            'artifactSha256' => $evidence['artifact']['sha256'],
            'baselineArtifactSha256' => $evidence['baselineArtifact']['sha256'],
            'dependencyInventorySha256' => $evidence['dependencyInventory']['sha256'],
            'provenanceInventorySha256' => $evidence['provenanceInventory']['sha256'],
            'platformVerificationSha256' => $evidence['platformVerification']['sha256'] ?? null,
            'signingIdentitySha256' => $evidence['signingIdentitySha256'],
        ];
        ksort($result, SORT_STRING);
        return $result;
    }

    private static function verifyEvidenceFiles(string $root, array $evidence): void
    {
        self::verifyFile($root, $evidence['artifact'], self::MAX_ARTIFACT_BYTES, 'artifact');
        self::verifyFile($root, $evidence['baselineArtifact'], self::MAX_ARTIFACT_BYTES, 'baseline artifact');
        self::verifyFile($root, $evidence['dependencyInventory'], self::MAX_INVENTORY_BYTES, 'dependency inventory');
        self::verifyFile($root, $evidence['provenanceInventory'], self::MAX_INVENTORY_BYTES, 'provenance inventory');
        self::verifyProvenanceEntries($root, $evidence['provenanceInventory']['path']);
        self::verifyDesktopPlatformEvidence($root, $evidence);
    }

    // ---- sign ------------------------------------------------------------

    /** `pam distribution:sign`: signs a validated draft into a new manifest. */
    public static function sign(string $draftPath, string $keyPath, string $outputPath): void
    {
        if (self::samePath($outputPath, $draftPath) || self::samePath($outputPath, $keyPath)) {
            throw Runtime::fail('distribution:sign output must differ from its draft and private key');
        }
        if (Files::lstat($outputPath) !== null) {
            throw Runtime::fail("refusing to overwrite distribution evidence: {$outputPath}");
        }
        $draftSource = self::readRegular($draftPath, self::MAX_MANIFEST_BYTES, 'draft manifest');
        try {
            $document = Json::decode($draftSource);
        } catch (\JsonException $error) {
            throw Runtime::fail('invalid distribution draft JSON: ' . $error->getMessage());
        }
        if (!$document instanceof \stdClass) {
            throw Runtime::fail('distribution draft must be an object');
        }
        foreach (['signingIdentitySha256', 'signingPublicKey', 'manifestSignature'] as $field) {
            if (property_exists($document, $field)) {
                throw Runtime::fail("distribution draft must not contain {$field}");
            }
        }
        $secretKey = self::readSigningKey($keyPath);
        try {
            $publicKey = sodium_crypto_sign_publickey_from_secretkey($secretKey);
            $document->signingIdentitySha256 = hash('sha256', $publicKey);
            $document->signingPublicKey = base64_encode($publicKey);
            $payload = Json::encode($document, false, true);
            $signature = sodium_crypto_sign_detached($payload, $secretKey);
        } finally {
            sodium_memzero($secretKey);
        }
        $document->manifestSignature = base64_encode($signature);
        $signed = Json::encode($document, true, true);
        if (strlen($signed) > self::MAX_MANIFEST_BYTES) {
            throw Runtime::fail('signed distribution evidence exceeds the manifest limit');
        }
        $evidence = self::decodeEvidence($signed, 'invalid signed distribution evidence: ');
        self::validateContract($evidence);
        self::verifyManifestSignature($signed, $evidence);
        self::verifyEvidenceFiles(self::parent($outputPath), $evidence);
        Files::writeNew(
            $outputPath,
            $signed . "\n",
            self::format("cannot create {$outputPath}: ") . '%s',
            self::format("cannot write {$outputPath}: ") . '%s',
        );
    }

    /** The 64-byte libsodium secret key derived from the protected base64 seed. */
    private static function readSigningKey(string $path): string
    {
        $stat = Files::lstat($path);
        if ($stat === null) {
            throw Runtime::fail("cannot inspect evidence private key {$path}: " . Runtime::osError($path));
        }
        if (Files::isSymlink($stat) || !Files::isRegular($stat)) {
            throw Runtime::fail('evidence private key must be a regular, non-symlink file');
        }
        if (($stat['mode'] & 0077) !== 0) {
            throw Runtime::fail('evidence private key permissions must not grant group or other access');
        }
        if ($stat['size'] === 0 || $stat['size'] > 128) {
            throw Runtime::fail('evidence private key must contain bounded canonical base64');
        }
        $source = @file_get_contents($path);
        if ($source === false) {
            throw Runtime::fail("cannot read evidence private key {$path}: " . Runtime::osError($path));
        }
        $source = rtrim($source, "\r\n");
        $seed = base64_decode($source, true);
        $canonical = $seed !== false && base64_encode($seed) === $source;
        sodium_memzero($source);
        if (!$canonical || strlen($seed) > SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            if (is_string($seed)) {
                sodium_memzero($seed);
            }
            throw Runtime::fail('evidence private key must be canonical base64');
        }
        if (strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            sodium_memzero($seed);
            throw Runtime::fail('evidence private key must be canonical padded base64');
        }
        $keypair = sodium_crypto_sign_seed_keypair($seed);
        sodium_memzero($seed);
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        sodium_memzero($keypair);
        return $secretKey;
    }

    // ---- contract --------------------------------------------------------

    private static function validateContract(array $evidence): void
    {
        if ($evidence['schemaVersion'] !== 1) {
            throw Runtime::fail('schemaVersion must be 1');
        }
        if ($evidence['releaseVersion'] !== null && !Semver::validRelease($evidence['releaseVersion'])) {
            throw Runtime::fail('releaseVersion must use canonical v-prefixed SemVer');
        }
        $issued = $evidence['issuedAtUnix'];
        $expires = $evidence['expiresAtUnix'];
        if (($issued !== null) !== ($expires !== null)) {
            throw Runtime::fail('issuedAtUnix and expiresAtUnix must be declared together');
        }
        if ($issued !== null && ($issued === 0 || $expires <= $issued || $expires - $issued > self::UPDATE_MAX_VALIDITY_SECONDS)) {
            throw Runtime::fail('signed update freshness window is invalid or exceeds 31 days');
        }
        $surface = self::parseSurface($evidence['surfaceCode']);
        $platform = self::parsePlatform($evidence['platformCode']);
        self::parseArchitecture($evidence['architectureCode']);
        $package = self::parsePackage($evidence['packageCode']);
        $desktopPlatforms = [self::PLATFORM_LINUX, self::PLATFORM_MACOS, self::PLATFORM_WINDOWS];
        $validPlatform = $surface === self::SURFACE_NATIVE
            ? in_array($platform, [self::PLATFORM_ANDROID, self::PLATFORM_IOS], true)
            : in_array($platform, $desktopPlatforms, true);
        if (!$validPlatform) {
            throw Runtime::fail('platformCode is incompatible with surfaceCode');
        }
        $validPackage = match ($platform) {
            self::PLATFORM_LINUX => in_array($package, [self::PACKAGE_ARCHIVE, self::PACKAGE_DEB, self::PACKAGE_RPM, self::PACKAGE_APPIMAGE], true),
            self::PLATFORM_MACOS => in_array($package, [self::PACKAGE_ARCHIVE, self::PACKAGE_DMG, self::PACKAGE_PKG], true),
            self::PLATFORM_WINDOWS => in_array($package, [self::PACKAGE_ARCHIVE, self::PACKAGE_MSI, self::PACKAGE_NSIS], true),
            self::PLATFORM_ANDROID => $package === self::PACKAGE_AAB,
            default => $package === self::PACKAGE_IPA,
        };
        if (!$validPackage) {
            throw Runtime::fail('packageCode is incompatible with platformCode');
        }
        if ($surface === self::SURFACE_DESKTOP) {
            $nativeInstaller = match ($platform) {
                self::PLATFORM_LINUX => in_array($package, [self::PACKAGE_DEB, self::PACKAGE_RPM, self::PACKAGE_APPIMAGE], true),
                self::PLATFORM_MACOS => in_array($package, [self::PACKAGE_DMG, self::PACKAGE_PKG], true),
                self::PLATFORM_WINDOWS => in_array($package, [self::PACKAGE_MSI, self::PACKAGE_NSIS], true),
                default => false,
            };
            if ($package === self::PACKAGE_ARCHIVE) {
                if ($evidence['platformVerification'] !== null) {
                    throw Runtime::fail('portable Desktop archives must not claim native platformVerification');
                }
            } elseif ($nativeInstaller) {
                $verification = $evidence['platformVerification']
                    ?? throw Runtime::fail('native Desktop installer certification requires platformVerification');
                self::validateEvidenceFile($verification, self::MAX_MANIFEST_BYTES, 'Desktop platform verification');
            } else {
                throw Runtime::fail('Desktop certification requires a portable archive or native installer packageCode');
            }
        } elseif ($evidence['platformVerification'] !== null) {
            throw Runtime::fail('platformVerification is reserved for Desktop certification');
        }
        self::validateRevision($evidence['revision'], 'revision');
        self::validateRevision($evidence['baselineRevision'], 'baselineRevision');
        if ($evidence['hostImage'] === '' || strlen($evidence['hostImage']) > 256) {
            throw Runtime::fail('hostImage must contain 1 to 256 bytes');
        }
        if ($evidence['generatedAtUnixMs'] === 0) {
            throw Runtime::fail('generatedAtUnixMs must be positive');
        }
        if ($evidence['installedBytes'] === 0) {
            throw Runtime::fail('installedBytes must be positive');
        }
        if ($evidence['launchMillis'] === 0 || $evidence['firstSuccessMillis'] === 0) {
            throw Runtime::fail('launchMillis and firstSuccessMillis must be positive');
        }
        self::validateSha256($evidence['signingIdentitySha256'], 'signingIdentitySha256');
        self::validateChecks($evidence['checks']);
    }

    private static function parseSurface(int $value): int
    {
        if ($value < 1 || $value > 3) {
            throw Runtime::fail('surfaceCode must be Runtime (1), Native (2), or Desktop (3)');
        }
        return $value;
    }

    private static function parsePlatform(int $value): int
    {
        if ($value < 1 || $value > 5) {
            throw Runtime::fail('platformCode must be between 1 and 5');
        }
        return $value;
    }

    private static function parseArchitecture(int $value): int
    {
        if ($value < 1 || $value > 2) {
            throw Runtime::fail('architectureCode must be x86_64 (1) or arm64 (2)');
        }
        return $value;
    }

    private static function parsePackage(int $value): int
    {
        if ($value < 1 || $value > 10) {
            throw Runtime::fail('packageCode must be between 1 and 10');
        }
        return $value;
    }

    private static function verifyManifestSignature(string $source, array $evidence): void
    {
        $publicKey = base64_decode($evidence['signingPublicKey'], true);
        if ($publicKey === false) {
            throw Runtime::fail('signingPublicKey must be canonical base64');
        }
        if (base64_encode($publicKey) !== $evidence['signingPublicKey']) {
            // The Rust engine rejects non-canonical padding while decoding.
            throw Runtime::fail('signingPublicKey must be canonical base64');
        }
        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw Runtime::fail('signingPublicKey must decode to 32 bytes');
        }
        if (hash('sha256', $publicKey) !== $evidence['signingIdentitySha256']) {
            throw Runtime::fail('signingIdentitySha256 does not match signingPublicKey');
        }
        $signature = base64_decode($evidence['manifestSignature'], true);
        if ($signature === false || base64_encode($signature) !== $evidence['manifestSignature']) {
            throw Runtime::fail('manifestSignature must be canonical base64');
        }
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw Runtime::fail('manifestSignature must decode to 64 bytes');
        }
        try {
            $document = Json::decode($source);
        } catch (\JsonException $error) {
            throw Runtime::fail('invalid distribution evidence JSON: ' . $error->getMessage());
        }
        if (!$document instanceof \stdClass) {
            throw Runtime::fail('distribution evidence must be an object');
        }
        if (!property_exists($document, 'manifestSignature')) {
            throw Runtime::fail('distribution evidence is missing manifestSignature');
        }
        unset($document->manifestSignature);
        $payload = Json::encode($document, false, true);
        try {
            // Rejects encodings that are not points of the curve, as
            // `VerifyingKey::from_bytes` does.
            sodium_crypto_sign_ed25519_pk_to_curve25519($publicKey);
        } catch (\SodiumException) {
            throw Runtime::fail('signingPublicKey is not a valid Ed25519 key');
        }
        if (!sodium_crypto_sign_verify_detached($signature, $payload, $publicKey)) {
            throw Runtime::fail('manifestSignature did not verify against the canonical evidence');
        }
    }

    /** @param list<array{checkCode: int, resultCode: int, durationMillis: int}> $checks */
    private static function validateChecks(array $checks): void
    {
        $message = 'checks must contain every checkCode from 1 through 7 exactly once';
        if (count($checks) !== 7) {
            throw Runtime::fail($message);
        }
        $codes = [];
        foreach ($checks as $check) {
            if ($check['checkCode'] < 1 || $check['checkCode'] > 7) {
                throw Runtime::fail('checkCode must be between 1 and 7');
            }
            if (isset($codes[$check['checkCode']])) {
                throw Runtime::fail($message);
            }
            $codes[$check['checkCode']] = true;
            if ($check['resultCode'] !== self::RESULT_PASSED) {
                throw Runtime::fail("checkCode {$check['checkCode']} did not pass with resultCode 1");
            }
            if ($check['durationMillis'] === 0) {
                throw Runtime::fail("checkCode {$check['checkCode']} durationMillis must be positive");
            }
        }
    }

    private static function verifyFile(string $root, array $evidence, int $limit, string $label): void
    {
        self::validateEvidenceFile($evidence, $limit, $label);
        $path = Runtime::join($root, $evidence['path']);
        $stat = Files::lstat($path);
        if ($stat === null) {
            throw Runtime::fail("cannot inspect {$label} {$path}: " . Runtime::osError($path));
        }
        if (Files::isSymlink($stat) || !Files::isRegular($stat)) {
            throw Runtime::fail("{$label} must be a regular, non-symlink file");
        }
        if ($stat['size'] !== $evidence['bytes']) {
            throw Runtime::fail("{$label} byte size does not match the manifest");
        }
        if (self::hashFile($path, $limit) !== $evidence['sha256']) {
            throw Runtime::fail("{$label} SHA-256 does not match the manifest");
        }
    }

    private static function validateEvidenceFile(array $evidence, int $limit, string $label): void
    {
        self::validateRelativePath($evidence['path'], $label);
        self::validateSha256($evidence['sha256'], "{$label} sha256");
        if ($evidence['bytes'] === 0 || $evidence['bytes'] > $limit) {
            throw Runtime::fail("{$label} bytes must be between 1 and {$limit}");
        }
    }

    private static function verifyProvenanceEntries(string $root, string $inventoryPath): void
    {
        $inventory = Runtime::join($root, $inventoryPath);
        $source = @file_get_contents($inventory);
        if ($source === false) {
            throw Runtime::fail('cannot read provenance inventory: ' . Runtime::osError($inventory));
        }
        if (preg_match('//u', $source) !== 1) {
            throw Runtime::fail('provenance inventory must be UTF-8');
        }
        $paths = [];
        $entries = 0;
        foreach (self::lines($source) as $index => $line) {
            $entries++;
            if ($entries > 256) {
                throw Runtime::fail('provenance inventory exceeds 256 entries');
            }
            $separator = strpos($line, '  ');
            if ($separator === false) {
                throw Runtime::fail('provenance inventory line ' . ($index + 1) . ' is not canonical');
            }
            $sha256 = substr($line, 0, $separator);
            $path = substr($line, $separator + 2);
            self::validateSha256($sha256, 'provenance entry sha256');
            self::validateRelativePath($path, 'provenance entry');
            if (isset($paths[$path])) {
                throw Runtime::fail('provenance inventory contains a duplicate path');
            }
            $paths[$path] = true;
            $referenced = Runtime::join($root, $path);
            $stat = Files::lstat($referenced);
            if ($stat === null) {
                throw Runtime::fail("cannot inspect provenance entry {$referenced}: " . Runtime::osError($referenced));
            }
            if (Files::isSymlink($stat) || !Files::isRegular($stat)) {
                throw Runtime::fail('provenance entry must be a regular, non-symlink file');
            }
            if ($stat['size'] > self::MAX_INVENTORY_BYTES) {
                throw Runtime::fail('provenance entry exceeds the inventory file limit');
            }
            if (self::hashFile($referenced, self::MAX_INVENTORY_BYTES) !== $sha256) {
                throw Runtime::fail("provenance entry SHA-256 mismatch: {$path}");
            }
        }
        if ($entries === 0) {
            throw Runtime::fail('provenance inventory must contain at least one entry');
        }
    }

    /** Rust `str::lines`: `\n` or `\r\n` terminated, no trailing empty line. */
    private static function lines(string $source): array
    {
        if ($source === '') {
            return [];
        }
        $lines = explode("\n", $source);
        if (end($lines) === '') {
            array_pop($lines);
        }
        return array_map(static fn (string $line): string => str_ends_with($line, "\r") ? substr($line, 0, -1) : $line, $lines);
    }

    private static function verifyDesktopPlatformEvidence(string $root, array $evidence): void
    {
        if ($evidence['surfaceCode'] !== self::SURFACE_DESKTOP || $evidence['packageCode'] === self::PACKAGE_ARCHIVE) {
            return;
        }
        $file = $evidence['platformVerification']
            ?? throw Runtime::fail('Desktop certification requires platformVerification');
        self::verifyFile($root, $file, self::MAX_MANIFEST_BYTES, 'Desktop platform verification');
        $source = self::readRegular(Runtime::join($root, $file['path']), self::MAX_MANIFEST_BYTES, 'Desktop platform verification');
        $report = self::decodeStruct($source, self::DESKTOP_PLATFORM_VERIFICATION, 'DesktopPlatformVerification', 'invalid Desktop platform verification JSON: ');
        if ($report['schemaVersion'] !== 1
            || $report['surfaceCode'] !== self::SURFACE_DESKTOP
            || $report['platformCode'] !== $evidence['platformCode']
            || $report['packageCode'] !== $evidence['packageCode']) {
            throw Runtime::fail('Desktop platform verification does not match the certified installer');
        }
        $platform = self::parsePlatform($report['platformCode']);
        $expectedSignature = match ($platform) {
            self::PLATFORM_LINUX => self::SIGNATURE_LINUX_PACKAGE,
            self::PLATFORM_MACOS => self::SIGNATURE_APPLE_DEVELOPER_ID,
            self::PLATFORM_WINDOWS => self::SIGNATURE_WINDOWS_AUTHENTICODE,
            default => throw Runtime::fail('Desktop platform verification requires a desktop platform'),
        };
        $expectedNotarization = $platform === self::PLATFORM_MACOS ? self::NOTARIZATION_PASSED : self::NOTARIZATION_NOT_APPLICABLE;
        if ($report['signatureKindCode'] !== $expectedSignature
            || $report['signatureResultCode'] !== self::RESULT_PASSED
            || $report['notarizationResultCode'] !== $expectedNotarization
            || $report['sandboxResultCode'] !== self::RESULT_PASSED
            || $report['updateRecoveryResultCode'] !== self::RESULT_PASSED
            || $report['verifiedAtUnix'] === 0) {
            throw Runtime::fail('Desktop platform verification contains an invalid trust result');
        }
        self::validateSha256($report['publisherIdentitySha256'], 'Desktop publisher identity');
        self::validateSha256($report['artifactSha256'], 'Desktop verified artifact');
        if ($report['artifactSha256'] !== $evidence['artifact']['sha256']) {
            throw Runtime::fail('Desktop platform verification digest does not match the certified installer');
        }
        self::verifyFile($root, $report['publisherCertificate'], self::MAX_MANIFEST_BYTES, 'Desktop publisher certificate');
        if ($report['publisherCertificate']['sha256'] !== $report['publisherIdentitySha256']) {
            throw Runtime::fail('Desktop publisher identity does not match publisherCertificate');
        }
        foreach ([
            ['signatureProof', 'Desktop signature proof'],
            ['sandboxProof', 'Desktop sandbox proof'],
            ['updateRecoveryProof', 'Desktop update-recovery proof'],
        ] as [$field, $label]) {
            self::verifyFile($root, $report[$field], self::MAX_INVENTORY_BYTES, $label);
        }
        $proof = $report['notarizationProof'];
        if ($platform === self::PLATFORM_MACOS) {
            if ($proof === null) {
                throw Runtime::fail('macOS Desktop verification requires notarizationProof');
            }
            self::verifyFile($root, $proof, self::MAX_INVENTORY_BYTES, 'Desktop notarization proof');
        } elseif ($proof !== null) {
            throw Runtime::fail('notarizationProof is permitted only for macOS Desktop');
        }
    }

    // ---- primitives ------------------------------------------------------

    private static function readRegular(string $path, int $limit, string $label): string
    {
        $stat = Files::lstat($path);
        if ($stat === null) {
            throw Runtime::fail("cannot inspect {$label} {$path}: " . Runtime::osError($path));
        }
        if (Files::isSymlink($stat) || !Files::isRegular($stat)) {
            throw Runtime::fail("{$label} must be a regular, non-symlink file");
        }
        if ($stat['size'] > $limit) {
            throw Runtime::fail("{$label} exceeds the {$limit}-byte limit");
        }
        $source = @file_get_contents($path);
        if ($source === false) {
            throw Runtime::fail("cannot read {$label} {$path}: " . Runtime::osError($path));
        }
        return $source;
    }

    private static function hashFile(string $path, int $limit): string
    {
        return Files::sha256(
            $path,
            $limit,
            self::format("cannot open {$path}: ") . '%s',
            "{$path} exceeds the hashing limit",
        )[0];
    }

    /** Escapes `%` so a path can be embedded in a sprintf() format. */
    private static function format(string $text): string
    {
        return str_replace('%', '%%', $text);
    }

    private static function validateRelativePath(string $value, string $label): void
    {
        $valid = $value !== '' && !str_contains($value, '\\') && $value[0] !== '/';
        if ($valid) {
            $components = self::components($value);
            foreach ($components as $component) {
                if ($component === '.' || $component === '..'
                    || preg_match('/^[A-Za-z0-9._-]+$/', $component) !== 1) {
                    $valid = false;
                    break;
                }
            }
        }
        if (!$valid) {
            throw Runtime::fail("{$label} path must be a portable canonical relative path");
        }
    }

    /**
     * Rust `Path::components` of a Unix path: `/` (root), a leading `.`, and
     * the normal parts; repeated separators and inner `.` are dropped.
     *
     * @return list<string>
     */
    private static function components(string $path): array
    {
        $components = [];
        if (str_starts_with($path, '/')) {
            $components[] = '/';
        }
        $parts = explode('/', $path);
        foreach ($parts as $index => $part) {
            if ($part === '') {
                continue;
            }
            if ($part === '.' && !($index === 0 && $components === [])) {
                continue;
            }
            $components[] = $part;
        }
        return $components;
    }

    /** Rust `Path::strip_prefix` (component-wise); null when it is not a prefix. */
    private static function stripPrefix(string $path, string $root): ?string
    {
        $pathComponents = self::components($path);
        $rootComponents = self::components($root);
        if (array_slice($pathComponents, 0, count($rootComponents)) !== $rootComponents) {
            return null;
        }
        return implode('/', array_slice($pathComponents, count($rootComponents)));
    }

    private static function samePath(string $left, string $right): bool
    {
        return self::components($left) === self::components($right);
    }

    /** Rust `path.parent().unwrap_or(".")`: `a.json` -> ``, `d/a.json` -> `d`. */
    private static function parent(string $path): string
    {
        $components = self::components($path);
        if ($components === [] || $components === ['/']) {
            return '.';
        }
        array_pop($components);
        if ($components === []) {
            return '';
        }
        if ($components[0] === '/') {
            return '/' . implode('/', array_slice($components, 1));
        }
        return implode('/', $components);
    }

    private static function validateRevision(string $value, string $name): void
    {
        if (!in_array(strlen($value), [40, 64], true) || preg_match('/^[0-9a-f]+$/', $value) !== 1) {
            throw Runtime::fail("{$name} must be a lowercase 40- or 64-character commit hash");
        }
    }

    private static function validateSha256(string $value, string $name): void
    {
        if (strlen($value) !== 64 || preg_match('/^[0-9a-f]+$/', $value) !== 1) {
            throw Runtime::fail("{$name} must be a lowercase SHA-256");
        }
    }

    // ---- strict decoding (serde `deny_unknown_fields`) -------------------

    /** @return array<string, mixed> */
    private static function decodeEvidence(string $source, string $prefix): array
    {
        return self::decodeStruct($source, self::DISTRIBUTION_EVIDENCE, 'DistributionEvidence', $prefix);
    }

    /** @return array<string, mixed> */
    private static function decodeStruct(string $source, array $schema, string $name, string $prefix): array
    {
        try {
            $document = Json::decode($source);
        } catch (\JsonException $error) {
            throw Runtime::fail($prefix . $error->getMessage());
        }
        try {
            return self::structure($document, $schema, $name);
        } catch (\UnexpectedValueException $error) {
            throw Runtime::fail($prefix . $error->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private static function structure(mixed $value, array $schema, string $name): array
    {
        if (!$value instanceof \stdClass) {
            throw new \UnexpectedValueException('invalid type: ' . self::unexpected($value) . ", expected struct {$name}");
        }
        $result = [];
        foreach (get_object_vars($value) as $key => $item) {
            $key = (string) $key;
            if (!array_key_exists($key, $schema)) {
                throw new \UnexpectedValueException("unknown field `{$key}`, " . self::expectedFields(array_keys($schema)));
            }
            $result[$key] = self::field($item, $schema[$key]);
        }
        $ordered = [];
        foreach ($schema as $key => $type) {
            if (array_key_exists($key, $result)) {
                $ordered[$key] = $result[$key];
            } elseif ($type[0] === '?') {
                $ordered[$key] = null;
            } else {
                throw new \UnexpectedValueException("missing field `{$key}`");
            }
        }
        return $ordered;
    }

    private static function field(mixed $value, string $type): mixed
    {
        if ($type[0] === '?') {
            return $value === null ? null : self::field($value, substr($type, 1));
        }
        return match ($type) {
            'u8' => self::unsigned($value, 255, 'u8'),
            'u64' => self::unsigned($value, PHP_INT_MAX, 'u64'),
            'string' => is_string($value) ? $value : throw new \UnexpectedValueException('invalid type: ' . self::unexpected($value) . ', expected a string'),
            'file' => self::structure($value, self::EVIDENCE_FILE, 'EvidenceFile'),
            'checks' => is_array($value)
                ? array_map(static fn (mixed $check): array => self::structure($check, self::EVIDENCE_CHECK, 'EvidenceCheck'), $value)
                : throw new \UnexpectedValueException('invalid type: ' . self::unexpected($value) . ', expected a sequence'),
        };
    }

    private static function unsigned(mixed $value, int $maximum, string $type): int
    {
        if (!is_int($value)) {
            throw new \UnexpectedValueException('invalid type: ' . self::unexpected($value) . ", expected {$type}");
        }
        if ($value < 0 || $value > $maximum) {
            throw new \UnexpectedValueException("invalid value: integer `{$value}`, expected {$type}");
        }
        return $value;
    }

    private static function unexpected(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean `' . ($value ? 'true' : 'false') . '`',
            is_int($value) => "integer `{$value}`",
            is_float($value) => 'floating point `' . Json::encode($value, false) . '`',
            is_string($value) => 'string ' . Json::string($value),
            is_array($value) => 'sequence',
            default => 'map',
        };
    }

    /** @param list<string> $fields */
    private static function expectedFields(array $fields): string
    {
        $quoted = array_map(static fn (string $field): string => "`{$field}`", $fields);
        return match (count($quoted)) {
            1 => "expected {$quoted[0]}",
            2 => "expected {$quoted[0]} or {$quoted[1]}",
            default => 'expected one of ' . implode(', ', $quoted),
        };
    }
}
