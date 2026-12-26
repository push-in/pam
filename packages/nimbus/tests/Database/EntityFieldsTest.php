<?php

declare(strict_types=1);

namespace Nimbus\Tests\Database;

use Arcano\ORM\Mapper\Mapper;
use Arcano\ORM\Schema;
use Nimbus\Database\EntityFields;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EntityFields::class)]
final class EntityFieldsTest extends TestCase
{
    public function testEverySpellingOfASecretMatches(): void
    {
        foreach (EntityFields::SECRETS as $secret) {
            $camel = lcfirst(str_replace('_', '', ucwords($secret, '_')));
            foreach ([$secret, $camel, strtoupper($secret), str_replace('_', '-', $secret)] as $spelling) {
                self::assertTrue(EntityFields::isSecret($spelling), $spelling);
            }
        }
        self::assertTrue(EntityFields::isSecret('totpSecret'));
        self::assertTrue(EntityFields::isSecret('twoFactorRecoveryCodes'));
        self::assertSame('apitoken', EntityFields::normalize('API-Token'));
    }

    public function testOtherNamesAreNotSecrets(): void
    {
        foreach (['id', 'email', 'title', 'secretary', 'tokens', 'token', 'password_changed_at', 'recovery_email', 'api_token_last_used_at'] as $name) {
            self::assertFalse(EntityFields::isSecret($name), $name);
        }
    }

    public function testASecretNameContainsAPartInAnySpelling(): void
    {
        foreach (['accessToken', 'access_token', 'client_secret', 'clientSecret', 'webhook_secret', 'api_key', 'API-KEY',
            'smtp_password', 'smtpPassword', 'privateKey', 'oauthCredentials', 'session_id', 'jwt', 'database_dsn'] as $name) {
            self::assertTrue(EntityFields::isSecretName($name), $name);
        }
        foreach (EntityFields::SECRET_NAME_PARTS as $part) {
            self::assertTrue(EntityFields::isSecretName('my_' . $part . '_value'), $part);
        }
        foreach (EntityFields::SECRETS as $secret) {
            self::assertTrue(EntityFields::isSecretName($secret), 'The floor is a secret name too: ' . $secret);
        }
        foreach (['id', 'email', 'title', 'api_url', 'key', 'monkey', 'description', 'author'] as $name) {
            self::assertFalse(EntityFields::isSecretName($name), $name);
        }
    }

    /**
     * #1180: one-time codes, PINs and wallet keys. `otp` only matches as a whole word and `pin`
     * only as the last word (or in `pin_code`/`pin_hash`), so `footprint`, `screenshotPath`,
     * `shipping`, `opinion` and `pinColor` stay plain names. TOTP, MFA, backup and OAuth
     * authorization codes and card security codes (`cvv`, `cvc`, `securityCode`) too.
     */
    public function testCodePinAndWalletKeyNamesAreSecretNames(): void
    {
        foreach (['passcode', 'pinHash', 'pin_code', 'otp', 'otpCode', 'OTP_CODE', 'smsOTPCode', 'otp-hash', 'sms_otp',
            'smsCode', 'verificationCode', 'email_verification_code', 'resetCode', 'oneTimeCode', 'twoFactorCode',
            'privKey', 'mnemonic', 'seedPhrase', 'pin', 'walletPin', 'otpAttempts', 'totp', 'totpCode', 'mfaCode',
            'backupCode', 'backup_codes', 'authCode', 'oauth_auth_code', 'cvv', 'CVC', 'cardCvv', 'card_cvc',
            'securityCode', 'pinNumber'] as $name) {
            self::assertTrue(EntityFields::isSecretName($name), $name);
        }
        foreach (['footprint', 'screenshotPath', 'hotplug', 'shipping', 'opinion', 'mapping', 'pinColor', 'pinned', 'spin',
            'barcode', 'postcode', 'zip_code', 'zipcode', 'countryCode', 'promoCode', 'authorCode', 'phoneNumber'] as $name) {
            self::assertFalse(EntityFields::isSecretName($name), $name);
        }
    }

    /** A name whose last words name a code holds the code even as a number; a counter does not. */
    public function testACodeNameEndsWithTheCode(): void
    {
        foreach (EntityFields::CODE_NAMES as $code) {
            self::assertTrue(EntityFields::isSecretCodeName($code), $code);
            self::assertTrue(EntityFields::isSecretName($code), $code);
        }
        foreach (['otp', 'smsOtp', 'otp_code', 'OTPCode', 'walletPin', 'user-pin', 'passCode', 'email_verification_code',
            'twoFactorCode', 'recovery_code', 'totp', 'totpCode', 'mfa_code', 'backupCode', 'authCode', 'cardCvv',
            'card_cvc', 'securityCode', 'pinNumber'] as $name) {
            self::assertTrue(EntityFields::isSecretCodeName($name), $name);
        }
        foreach (['otpAttempts', 'otp_expires_at', 'pinColor', 'pinHash', 'passcodeLength', 'code', 'barcode', 'spin',
            'apiToken', 'totpAttempts', 'cvvLength', 'zipcode', 'countryCode', 'promoCode'] as $name) {
            self::assertFalse(EntityFields::isSecretCodeName($name), $name);
        }
        self::assertTrue(EntityFields::isSecretCodeName('email_verification-code'));
        self::assertFalse(EntityFields::isSecretCodeName('user.pin2'));
        self::assertFalse(EntityFields::isSecretName('__'));
    }

    public function testAFieldIsASecretByItsPropertyOrItsColumn(): void
    {
        self::assertTrue(EntityFields::isSecretField('apiToken'));
        self::assertTrue(EntityFields::isSecretField('key', ['key' => 'api_token']), 'A secret column behind another property name.');
        self::assertTrue(EntityFields::isSecretField('secret', ['secret' => 'value']), 'A secret property over another column.');
        self::assertFalse(EntityFields::isSecretField('title', ['title' => 'title']));
        self::assertFalse(EntityFields::isSecretField('apiTokenLastUsedAt'));
    }

    public function testTheColumnOfAFieldComesFromTheSchemaOrSnakeCase(): void
    {
        self::assertSame('email_address', EntityFields::column('email', ['email' => 'email_address']));
        self::assertSame('customer_email', EntityFields::column('customerEmail'));
        self::assertSame('two_factor_recovery_codes', EntityFields::column('twoFactorRecoveryCodes', ['id' => 'id']));
        self::assertSame('id', EntityFields::column('id'));
    }

    public function testColumnsReadsTheCompiledSchema(): void
    {
        if (!class_exists(Schema::class)) {
            self::markTestSkipped('pushinbr/arcano is not installed.');
        }
        $schema = new Schema([
            'account' => [
                Schema::ENTITY => \stdClass::class,
                Schema::MAPPER => Mapper::class,
                Schema::DATABASE => 'default',
                Schema::TABLE => 'accounts',
                Schema::PRIMARY_KEY => 'id',
                Schema::COLUMNS => ['id' => 'id', 'apiToken' => 'api_token', 'customerEmail' => 'customer_email'],
            ],
            'note' => [
                Schema::MAPPER => Mapper::class,
                Schema::DATABASE => 'default',
                Schema::TABLE => 'notes',
                Schema::PRIMARY_KEY => 'id',
                Schema::COLUMNS => ['id', 'body'],
            ],
        ]);

        self::assertSame(
            ['id' => 'id', 'apiToken' => 'api_token', 'customerEmail' => 'customer_email'],
            EntityFields::columns($schema, 'account'),
        );
        self::assertSame(['id' => 'id', 'body' => 'body'], EntityFields::columns($schema, 'note'), 'A list of columns names its own properties.');
        self::assertSame([], EntityFields::columns($schema, 'missing'));
        self::assertSame([], EntityFields::columns($schema, ''));
    }
}
