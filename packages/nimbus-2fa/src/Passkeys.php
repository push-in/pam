<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor;

use Arcano\Database\Query\SelectQuery;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * Passkeys (WebAuthn) through web-auth/webauthn-lib: registration and authentication
 * ceremonies whose options are kept server-side as single-use challenges, and the stored
 * credentials (`webauthn_credentials`: public key, signature counter, backup flags).
 *
 * The relying party is `$rpId` (the site's registrable domain) and `$allowedOrigins` the exact
 * origins the browser may report (`https://app.example.com`). Registrations ask for no
 * attestation (`none`), as passkey providers do. Failed ceremonies return null or throw
 * `\InvalidArgumentException` with a generic message; the library's detail is not exposed.
 *
 * Every credential has a kind (`webauthn_credentials.kind`), and an instance only registers,
 * lists, deletes and accepts credentials of its own: `passkey` (the default, the sign-in and
 * second-factor passkeys of `TwoFactorLogin`) or `restore` (Android restore keys, see
 * `forRestoreKeys()`). A restore key, signed without user verification and kept in the cloud
 * backup, is never a second factor, and a second-factor passkey never signs in on the
 * restore endpoint.
 */
final class Passkeys
{
    public const string KIND_PASSKEY = 'passkey';

    public const string KIND_RESTORE = 'restore';

    private const string ANDROID_ORIGIN = 'android:apk-key-hash:';

    // The values of AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_*, spelled
    // out: a default parameter value or an argument that names a class of the library is
    // evaluated before the constructor can say the library is missing.
    private const string USER_VERIFICATION_PREFERRED = 'preferred';

    private const string USER_VERIFICATION_DISCOURAGED = 'discouraged';

    private readonly SerializerInterface $serializer;

    private readonly CeremonyStepManagerFactory $ceremonies;

    private readonly string $userVerification;

    /**
     * With `kind: restore` the instance holds the invariants of restore keys whatever the
     * other arguments say: Android app origins only and no user verification (see
     * `forRestoreKeys()`).
     *
     * @param list<string> $allowedOrigins
     * @param positive-int $timeoutMilliseconds
     *
     * @throws \InvalidArgumentException When the kind is unknown, or a restore-key origin is not
     *                                   an Android app origin.
     * @throws \LogicException           When web-auth/webauthn-lib is not installed.
     */
    public function __construct(
        private readonly TwoFactorStore $store,
        private readonly string $rpName,
        private readonly string $rpId,
        array $allowedOrigins,
        private readonly int $timeoutMilliseconds = 60_000,
        private readonly int $ttlSeconds = 300,
        string $userVerification = self::USER_VERIFICATION_PREFERRED,
        private readonly string $kind = self::KIND_PASSKEY,
    ) {
        // Before anything that names a class of the library.
        if (!class_exists(PublicKeyCredentialCreationOptions::class)) {
            throw new \LogicException('Passkeys require web-auth/webauthn-lib: composer require web-auth/webauthn-lib.');
        }
        if ($kind !== self::KIND_PASSKEY && $kind !== self::KIND_RESTORE) {
            throw new \InvalidArgumentException('The credential kind must be passkey or restore.');
        }
        if ($kind === self::KIND_RESTORE) {
            // A restore key signs without user verification and lives in the cloud backup:
            // a web origin would let a page sign in with it (#537).
            foreach ($allowedOrigins as $origin) {
                if (!str_starts_with($origin, self::ANDROID_ORIGIN) || strlen($origin) === strlen(self::ANDROID_ORIGIN)) {
                    throw new \InvalidArgumentException('Restore keys accept only Android app origins (android:apk-key-hash:...).');
                }
            }
            $userVerification = self::USER_VERIFICATION_DISCOURAGED;
        }
        $this->userVerification = $userVerification;
        if ($rpId === '' || $allowedOrigins === [] || $ttlSeconds < 30) {
            throw new \InvalidArgumentException('Passkeys need a relying party id, allowed origins and positive timeouts.');
        }
        $attestation = AttestationStatementSupportManager::create();
        $this->serializer = (new WebauthnSerializerFactory($attestation))->create();
        $this->ceremonies = new CeremonyStepManagerFactory();
        $this->ceremonies->setAllowedOrigins($allowedOrigins);
        $this->ceremonies->setAttestationStatementSupportManager($attestation);
    }

    /**
     * Restore keys of Android's Restore Credentials (`pam-native-credentials`): credentials of
     * the `restore` kind, accepted only from the app's own origins
     * (`android:apk-key-hash:<base64url SHA-256 of the signing certificate>`, never a web
     * origin) and asked for no user verification, since Android signs a restore without a
     * prompt. Registration options exclude only the subject's restore keys, and
     * `authenticate()` returns null for any passkey of the default kind.
     *
     * @param non-empty-list<string> $appOrigins
     * @param positive-int $timeoutMilliseconds
     *
     * @throws \InvalidArgumentException When an origin is not an Android app origin.
     * @throws \LogicException           When web-auth/webauthn-lib is not installed.
     */
    public static function forRestoreKeys(
        TwoFactorStore $store,
        string $rpName,
        string $rpId,
        array $appOrigins,
        int $timeoutMilliseconds = 60_000,
        int $ttlSeconds = 300,
    ): self {
        return new self(
            $store,
            $rpName,
            $rpId,
            $appOrigins,
            $timeoutMilliseconds,
            $ttlSeconds,
            self::USER_VERIFICATION_DISCOURAGED,
            self::KIND_RESTORE,
        );
    }

    /** The kind of credential this instance registers and accepts. */
    public function kind(): string
    {
        return $this->kind;
    }

    /**
     * Starts a registration: `options` go to `navigator.credentials.create({publicKey: ...})`
     * (after base64url decoding of the binary fields, as WebAuthn JSON helpers do), `token`
     * comes back with the result to `register()`.
     *
     * @return array{token: string, options: array<string, mixed>}
     */
    public function registrationOptions(string $subject, string $userName, string $displayName = ''): array
    {
        TwoFactorStore::assertSubject($subject);
        $this->assertKindColumn();
        $exclude = [];
        foreach ($this->rows($subject) as $row) {
            $exclude[] = PublicKeyCredentialDescriptor::create(
                PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                self::decode(TwoFactorStore::string($row['credential_id'] ?? null)),
                self::transports($row['transports'] ?? null),
            );
        }
        $handle = $this->userHandle($subject) ?? random_bytes(32);
        $options = PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create($this->rpName, $this->rpId),
            PublicKeyCredentialUserEntity::create($userName === '' ? $subject : $userName, $handle, $displayName === '' ? $userName : $displayName),
            random_bytes(32),
            [PublicKeyCredentialParameters::createPk(-7), PublicKeyCredentialParameters::createPk(-257)],
            AuthenticatorSelectionCriteria::create(
                userVerification: $this->userVerification,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED,
            ),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            $exclude,
            $this->timeoutMilliseconds,
        );
        $json = $this->toJson($options);
        $token = $this->store->createChallenge($this->purpose('register'), $subject, ['options' => $json], $this->ttlSeconds);
        return ['token' => $token, 'options' => self::decodeJson($json)];
    }

    /**
     * Finishes a registration with the browser's `PublicKeyCredential` as JSON.
     *
     * @throws \InvalidArgumentException When the token or the credential is not valid.
     */
    public function register(string $subject, #[\SensitiveParameter] string $token, string $credentialJson, string $name = 'Passkey'): Passkey
    {
        $this->assertKindColumn();
        $challenge = $this->store->challenge($this->purpose('register'), $token);
        if ($challenge === null || !hash_equals($challenge['subject'], $subject) || !$this->store->deleteChallenge($challenge['id'])) {
            throw new \InvalidArgumentException('The passkey registration expired or is not valid.');
        }
        try {
            $options = $this->serializer->deserialize(
                TwoFactorStore::string($challenge['payload']['options'] ?? null),
                PublicKeyCredentialCreationOptions::class,
                'json',
            );
            $credential = $this->serializer->deserialize($credentialJson, PublicKeyCredential::class, 'json');
            if (!$credential->response instanceof AuthenticatorAttestationResponse) {
                throw new \InvalidArgumentException('Not a passkey registration.');
            }
            $record = AuthenticatorAttestationResponseValidator::create($this->ceremonies->creationCeremony())
                ->check($credential->response, $options, $this->rpId);
        } catch (\Throwable $error) {
            throw new \InvalidArgumentException('The passkey could not be verified.', 0, $error);
        }
        $now = $this->store->now();
        $name = mb_substr(trim($name) === '' ? 'Passkey' : trim($name), 0, 100);
        $id = hash('sha256', $record->publicKeyCredentialId);
        $this->store->db()->insert('webauthn_credentials')->values([
            'id' => $id,
            ...$this->kindCondition(),
            'credential_id' => self::encode($record->publicKeyCredentialId),
            'subject' => $subject,
            'name' => $name,
            'user_handle' => self::encode($record->userHandle),
            'public_key' => self::encode($record->credentialPublicKey),
            'counter' => $record->counter,
            'transports' => json_encode(array_values($record->transports), JSON_THROW_ON_ERROR),
            'aaguid' => $record->aaguid->toRfc4122(),
            'attestation_type' => mb_substr($record->attestationType, 0, 32),
            'backup_eligible' => $record->backupEligible,
            'backup_status' => $record->backupStatus,
            'uv_initialized' => $record->uvInitialized,
            'created_at' => $now,
            'last_used_at' => null,
        ])->run();
        return new Passkey($id, $name, $now, null, $record->backupStatus);
    }

    /**
     * Starts an authentication for a subject's passkeys (or any discoverable passkey when null):
     * `options` go to `navigator.credentials.get({publicKey: ...})`.
     *
     * @return array{token: string, options: array<string, mixed>}
     */
    public function authenticationOptions(?string $subject = null): array
    {
        $this->assertKindColumn();
        $allow = [];
        if ($subject !== null) {
            TwoFactorStore::assertSubject($subject);
            foreach ($this->rows($subject) as $row) {
                $allow[] = PublicKeyCredentialDescriptor::create(
                    PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                    self::decode(TwoFactorStore::string($row['credential_id'] ?? null)),
                    self::transports($row['transports'] ?? null),
                );
            }
        }
        $options = PublicKeyCredentialRequestOptions::create(
            random_bytes(32),
            $this->rpId,
            $allow,
            $this->userVerification,
            $this->timeoutMilliseconds,
        );
        $json = $this->toJson($options);
        $token = $this->store->createChallenge($this->purpose('login'), $subject ?? '*', ['options' => $json], $this->ttlSeconds);
        return ['token' => $token, 'options' => self::decodeJson($json)];
    }

    /**
     * Verifies the browser's assertion and returns the passkey owner's subject; null when the
     * token, the credential or the signature is not valid, or the passkey belongs to another
     * subject than `$expectedSubject`. The signature counter and last use are updated.
     */
    public function authenticate(#[\SensitiveParameter] string $token, string $credentialJson, ?string $expectedSubject = null): ?string
    {
        $this->assertKindColumn();
        $challenge = $this->store->challenge($this->purpose('login'), $token);
        if ($challenge === null || !$this->store->deleteChallenge($challenge['id'])) {
            return null;
        }
        try {
            $options = $this->serializer->deserialize(
                TwoFactorStore::string($challenge['payload']['options'] ?? null),
                PublicKeyCredentialRequestOptions::class,
                'json',
            );
            $credential = $this->serializer->deserialize($credentialJson, PublicKeyCredential::class, 'json');
            if (!$credential->response instanceof AuthenticatorAssertionResponse) {
                return null;
            }
            $row = $this->ofKind($this->store->db()->select()->from('webauthn_credentials')
                ->where('id', hash('sha256', $credential->rawId)))->limit(1)->fetchAll()[0] ?? null;
            if (!is_array($row)) {
                return null;
            }
            $owner = TwoFactorStore::string($row['subject'] ?? null);
            if (($challenge['subject'] !== '*' && !hash_equals($challenge['subject'], $owner))
                || ($expectedSubject !== null && !hash_equals($expectedSubject, $owner))
            ) {
                return null;
            }
            $record = CredentialRecord::create(
                $credential->rawId,
                PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                self::transports($row['transports'] ?? null),
                TwoFactorStore::string($row['attestation_type'] ?? null),
                EmptyTrustPath::create(),
                Uuid::fromString(TwoFactorStore::string($row['aaguid'] ?? null)),
                self::decode(TwoFactorStore::string($row['public_key'] ?? null)),
                self::decode(TwoFactorStore::string($row['user_handle'] ?? null)),
                TwoFactorStore::int($row['counter'] ?? null),
                null,
                self::bool($row['backup_eligible'] ?? null),
                self::bool($row['backup_status'] ?? null),
                self::bool($row['uv_initialized'] ?? null),
            );
            $checked = AuthenticatorAssertionResponseValidator::create($this->ceremonies->requestCeremony())
                ->check($record, $credential->response, $options, $this->rpId, $credential->response->userHandle);
        } catch (\Throwable) {
            return null;
        }
        $this->store->db()->update('webauthn_credentials', [
            'counter' => $checked->counter,
            'backup_status' => $checked->backupStatus,
            'uv_initialized' => $checked->uvInitialized,
            'last_used_at' => $this->store->now(),
        ], ['id' => hash('sha256', $credential->rawId), ...$this->kindCondition()])->run();
        return $owner;
    }

    /** Whether the subject has a credential of this kind. */
    public function has(string $subject): bool
    {
        return $subject !== '' && $this->hasKindColumnOrIsPasskey() && $this->ofKind($this->store->db()->select(['id'])
            ->from('webauthn_credentials')->where('subject', $subject))->limit(1)->fetchAll() !== [];
    }

    /** @return list<Passkey> */
    public function list(string $subject): array
    {
        $passkeys = [];
        foreach ($this->rows($subject) as $row) {
            $passkeys[] = new Passkey(
                TwoFactorStore::string($row['id'] ?? null),
                TwoFactorStore::string($row['name'] ?? null),
                TwoFactorStore::int($row['created_at'] ?? null),
                ($row['last_used_at'] ?? null) === null ? null : TwoFactorStore::int($row['last_used_at']),
                self::bool($row['backup_status'] ?? null),
            );
        }
        return $passkeys;
    }

    /**
     * Deletes every credential of this kind of the subject (a sign-out everywhere, a password
     * reset, a revoked session: an old backup's restore key must not sign in later) and returns
     * how many. Credentials of the other kind stay.
     */
    public function deleteAll(string $subject): int
    {
        return $this->store->deleteWebauthnCredentials($subject, $this->kind);
    }

    public function delete(string $subject, string $id): bool
    {
        return $this->hasKindColumnOrIsPasskey()
            && $this->store->db()->delete('webauthn_credentials', ['subject' => $subject, 'id' => $id, ...$this->kindCondition()])->run() === 1;
    }

    /** @return list<array<array-key, mixed>> */
    private function rows(string $subject): array
    {
        if (!$this->hasKindColumnOrIsPasskey()) {
            return [];
        }
        $rows = $this->ofKind($this->store->db()->select()->from('webauthn_credentials')->where('subject', $subject))
            ->orderBy('created_at')->fetchAll();
        return array_values(array_filter($rows, is_array(...)));
    }

    private function userHandle(string $subject): ?string
    {
        $row = $this->ofKind($this->store->db()->select(['user_handle'])->from('webauthn_credentials')
            ->where('subject', $subject))->limit(1)->fetchAll()[0] ?? null;
        return is_array($row) && is_string($row['user_handle'] ?? null) ? self::decode($row['user_handle']) : null;
    }

    /**
     * Restore keys are only written to and read from a table that tells them apart: on the
     * 0.8.4 schema (no `kind` column) a restore key would be stored as, and pass for, a passkey.
     *
     * @throws \LogicException When this instance holds restore keys and the column is missing.
     */
    private function assertKindColumn(): void
    {
        if ($this->kind !== self::KIND_PASSKEY && !$this->store->hasCredentialKind()) {
            throw new \LogicException('Restore keys need the add_webauthn_credential_kind migration (WebauthnCredentialKindMigration).');
        }
    }

    /** Whether credentials of this kind can exist: the column is there, or this is the passkey kind. */
    private function hasKindColumnOrIsPasskey(): bool
    {
        return $this->kind === self::KIND_PASSKEY || $this->store->hasCredentialKind();
    }

    /**
     * The `kind` condition of this instance's rows; none on the 0.8.4 schema, where every
     * credential is a passkey (restore-key instances never reach a query there).
     *
     * @return array{kind?: string}
     */
    private function kindCondition(): array
    {
        return $this->store->hasCredentialKind() ? ['kind' => $this->kind] : [];
    }

    /**
     * @param SelectQuery<mixed> $query
     * @return SelectQuery<mixed>
     */
    private function ofKind(SelectQuery $query): SelectQuery
    {
        foreach ($this->kindCondition() as $column => $value) {
            $query->where($column, $value);
        }
        return $query;
    }

    /** Challenge purpose: ceremonies of one kind never finish with the other. */
    private function purpose(string $ceremony): string
    {
        return ($this->kind === self::KIND_PASSKEY ? 'passkey-' : 'restore-') . $ceremony;
    }

    private function toJson(object $options): string
    {
        return $this->serializer->serialize($options, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
            JsonEncode::OPTIONS => JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ]);
    }

    /** @return array<string, mixed> */
    private static function decodeJson(string $json): array
    {
        $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        $keyed = [];
        foreach (is_array($decoded) ? $decoded : [] as $key => $value) {
            $keyed[(string) $key] = $value;
        }
        return $keyed;
    }

    /** @return list<string> */
    private static function transports(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true, 4) : null;
        return is_array($decoded) ? array_values(array_filter($decoded, is_string(...))) : [];
    }

    private static function bool(mixed $value): ?bool
    {
        return $value === null ? null : (bool) $value;
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): string
    {
        $decoded = base64_decode(strtr($text, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }
}
