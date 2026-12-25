<?php

declare(strict_types=1);

namespace Nimbus\Database;

use Arcano\ORM\SchemaInterface;

/**
 * Names of the fields of Arcano entities: the column behind each property, and the floor of
 * names that hold credentials, which the ecosystem never shows, edits or records from an entity
 * (nimbus-admin, nimbus-audit).
 *
 * A field matches by its property name or by its column name, so `#[Column(name: 'api_token')]
 * public string $apiToken` is a secret both as `apiToken` and as `api_token`. Names compare
 * lowercase and without `_` or `-`: `apiToken`, `api_token` and `API-TOKEN` are one name.
 */
final class EntityFields
{
    /**
     * Fields that hold a credential, or what verifies one, in any spelling: passwords and their
     * hashes, remember and API tokens, token hashes, TOTP secrets and recovery codes (the
     * columns of nimbus-2fa included).
     */
    public const array SECRETS = [
        'password',
        'password_hash',
        'remember_token',
        'api_token',
        'token_hash',
        'secret',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'totp_secret',
        'recovery_codes',
    ];

    /**
     * Parts of a field or key name, compared as normalize() gives it, that mark it as holding
     * a credential: a name matches when it contains one (`accessToken`, `client_secret`,
     * `smtpPassword`, `api_key`). Every name of SECRETS is one too, and more: `tokenizer` and
     * `secretary` match as well, so callers keep the values that cannot be a credential (a
     * number, a boolean, a date). The rule of the admin panel and of the audit log
     * (isSecretName()).
     */
    public const array SECRET_NAME_PARTS = [
        'password', 'passwd', 'pwd', 'secret', 'token', 'apikey', 'privatekey', 'credential',
        'authorization', 'cookie', 'session', 'jwt', 'csrf', 'xsrf', 'dsn',
        'signingkey', 'encryptionkey', 'hmackey', 'accesskey', 'recoverycode',
        'passcode', 'pincode', 'pinhash', 'verificationcode', 'resetcode', 'onetimecode',
        'twofactorcode', 'smscode', 'privkey', 'mnemonic', 'seedphrase', 'mfacode', 'authcode',
        'backupcode', 'securitycode',
    ];

    /**
     * Words that mark a name as holding a credential wherever they stand in it (`otp`,
     * `otpHash`, `sms_otp`, `totpCode`, `cardCvv`). They only match as a whole word (see
     * words()): as a part, `otp` is inside `footprint` and `screenshotPath`, and `cvc` can be
     * inside an acronym.
     */
    public const array SECRET_NAME_WORDS = ['otp', 'totp', 'cvv', 'cvc'];

    /**
     * Names of a code that is often a number, compared with the last words of a name joined
     * (`otp`, `smsOtp`, `walletPin`, `pin_code`, `email_verification_code`): a field named so
     * holds a credential even as an integer, so callers mask a number there too. `pin` only
     * counts as the last word: `pinColor` is no secret, and as a part `pin` is inside
     * `shipping` and `opinion`.
     */
    public const array CODE_NAMES = [
        'otp', 'pin', 'otpcode', 'pincode', 'passcode', 'smscode', 'verificationcode', 'resetcode',
        'onetimecode', 'twofactorcode', 'recoverycode', 'totp', 'totpcode', 'mfacode', 'authcode',
        'backupcode', 'securitycode', 'cvv', 'cvc', 'pinnumber',
    ];

    /** @var array<string, true>|null SECRETS, normalized. */
    private static ?array $secrets = null;

    /** The name lowercase and without `_` or `-`: `apiToken`, `api_token` and `API-TOKEN` give `apitoken`. */
    public static function normalize(string $name): string
    {
        return strtolower(str_replace(['_', '-'], '', $name));
    }

    /** Whether a property or column name is one of SECRETS, in any spelling. */
    public static function isSecret(string $name): bool
    {
        self::$secrets ??= array_fill_keys(array_map(self::normalize(...), self::SECRETS), true);
        return isset(self::$secrets[self::normalize($name)]);
    }

    /**
     * Whether a property, column or key name contains one of SECRET_NAME_PARTS or a word of
     * SECRET_NAME_WORDS, or names a code (isSecretCodeName()), in any spelling.
     */
    public static function isSecretName(string $name): bool
    {
        $normalized = self::normalize($name);
        foreach (self::SECRET_NAME_PARTS as $part) {
            if (str_contains($normalized, $part)) {
                return true;
            }
        }
        return array_intersect(self::words($name), self::SECRET_NAME_WORDS) !== []
            || self::isSecretCodeName($name);
    }

    /**
     * Whether the last words of a name, joined, are one of CODE_NAMES (`otpCode`, `sms_otp`,
     * `userPin`, `EMAIL-VERIFICATION-CODE`): a code that a number can hold. Not `otpAttempts`
     * or `pinColor`, whose value says nothing of the code.
     */
    public static function isSecretCodeName(string $name): bool
    {
        $words = self::words($name);
        for ($i = count($words) - 1; $i >= 0; $i--) {
            if (in_array(implode('', array_slice($words, $i)), self::CODE_NAMES, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The words of a name, lowercase: split at `_`, `-`, `.`, spaces and the case changes of
     * camelCase (`smsOTPCode` gives `sms`, `otp`, `code`).
     *
     * @return list<string>
     */
    private static function words(string $name): array
    {
        $spaced = (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', ' ', $name);
        $words = preg_split('/[\s_.\-]+/', strtolower($spaced), -1, PREG_SPLIT_NO_EMPTY);
        return $words === false ? [] : $words;
    }

    /**
     * Whether a field holds a credential by its property name or by its column name.
     *
     * @param array<string, string> $columns Column name by property, as columns() returns.
     */
    public static function isSecretField(string $field, array $columns = []): bool
    {
        return self::isSecret($field) || self::isSecret(self::column($field, $columns));
    }

    /**
     * The column of a field: its entry in `$columns` or, without one, the snake_case of the
     * property name (`customerEmail` gives `customer_email`).
     *
     * @param array<string, string> $columns Column name by property, as columns() returns.
     */
    public static function column(string $field, array $columns = []): string
    {
        return $columns[$field] ?? strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $field));
    }

    /**
     * Column name by property of a role of the compiled schema (`#[Column(name: ...)]`); empty
     * when the schema does not define the role.
     *
     * @return array<string, string>
     */
    public static function columns(SchemaInterface $schema, string $role): array
    {
        if ($role === '' || !$schema->defines($role)) {
            return [];
        }
        $defined = $schema->define($role, SchemaInterface::COLUMNS);
        $columns = [];
        foreach (is_array($defined) ? $defined : [] as $field => $column) {
            if (is_string($column)) {
                $columns[is_int($field) ? $column : (string) $field] = $column;
            }
        }
        return $columns;
    }
}
