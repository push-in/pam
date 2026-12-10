<?php

declare(strict_types=1);

namespace Nimbus\Tests\Fixtures\Credentials;

use Arcano\Annotated\Annotation\Column;
use Arcano\Annotated\Annotation\Entity;

/**
 * A user whose credentials hide behind camelCase properties, renamed columns and `text` or
 * `json` types, next to ordinary fields of the same types.
 */
#[Entity(role: 'account', table: 'accounts')]
class Account
{
    #[Column(type: 'primary')]
    public ?int $id = null;

    #[Column(type: 'string')]
    public string $email = '';

    #[Column(type: 'string', name: 'password_hash')]
    public string $passwordHash = '';

    #[Column(type: 'string', name: 'remember_token', nullable: true)]
    public ?string $rememberToken = null;

    #[Column(type: 'string', name: 'api_token', nullable: true)]
    public ?string $apiToken = null;

    #[Column(type: 'string', name: 'two_factor_secret', nullable: true)]
    public ?string $twoFactorSecret = null;

    #[Column(type: 'text', name: 'two_factor_recovery_codes', nullable: true)]
    public ?string $twoFactorRecoveryCodes = null;

    #[Column(type: 'text', nullable: true)]
    public ?string $secret = null;

    /** A credential column behind a property name that is not one. */
    #[Column(type: 'string', name: 'totp_secret', nullable: true)]
    public ?string $authenticator = null;

    /** @var list<string>|null */
    #[Column(type: 'json', name: 'recovery_codes', nullable: true, typecast: 'json')]
    public ?array $backupCodes = null;

    #[Column(type: 'text', nullable: true)]
    public ?string $bio = null;

    /** @var array<string, mixed>|null */
    #[Column(type: 'json', nullable: true, typecast: 'json')]
    public ?array $settings = null;

    /** A `json` column read as text: no typecast. */
    #[Column(type: 'json', nullable: true)]
    public ?string $preferences = null;

    #[Column(type: 'datetime', name: 'password_changed_at', nullable: true)]
    public ?\DateTimeImmutable $passwordChangedAt = null;

    /** Hidden by default, with the widget of their column: `password*` fields in `text`, `json` and `enum` columns. */
    #[Column(type: 'text', name: 'password_history', nullable: true)]
    public ?string $passwordHistory = null;

    /** @var list<string>|null */
    #[Column(type: 'json', name: 'password_reuse', nullable: true, typecast: 'json')]
    public ?array $passwordReuse = null;

    #[Column(type: 'enum(weak,strong)', name: 'password_strength', nullable: true)]
    public ?string $passwordStrength = null;

    /** Hidden by default: a `password*` string column is a `password` input. */
    #[Column(type: 'string', name: 'password_hint', nullable: true)]
    public ?string $passwordHint = null;

    /** Shown: a `password*` number cannot hold a credential. */
    #[Column(type: 'integer', name: 'password_version', nullable: true)]
    public ?int $passwordVersion = null;

    /** Hidden by default: string columns whose names hold a credential (#524). */
    #[Column(type: 'string', name: 'access_token', nullable: true)]
    public ?string $accessToken = null;

    #[Column(type: 'string', name: 'client_secret', nullable: true)]
    public ?string $clientSecret = null;

    #[Column(type: 'string', name: 'webhook_secret', nullable: true)]
    public ?string $webhookSecret = null;

    #[Column(type: 'string', name: 'api_key', nullable: true)]
    public ?string $apiKey = null;

    #[Column(type: 'string', name: 'smtp_password', nullable: true)]
    public ?string $smtpPassword = null;

    /** Shown: a date and a number with a secret name cannot hold a credential. */
    #[Column(type: 'datetime', name: 'token_expires_at', nullable: true)]
    public ?\DateTimeImmutable $tokenExpiresAt = null;

    #[Column(type: 'integer', name: 'token_count', nullable: true)]
    public ?int $tokenCount = null;
}
