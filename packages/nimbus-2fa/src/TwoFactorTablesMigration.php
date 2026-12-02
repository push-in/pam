<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor;

use Arcano\Migrations\Migration;

/**
 * Creates `two_factor_credentials` (TOTP secret encrypted with the application key, the last
 * accepted time step, hashed recovery codes, failure counter), `two_factor_challenges`
 * (pending logins and passkey ceremonies, keyed by the SHA-256 of their token) and
 * `webauthn_credentials` (passkeys). Publish it with
 * `ArcanoMigrationManager::publish('create_two_factor_tables', TwoFactorTablesMigration::class)`.
 * Times are Unix seconds.
 */
final class TwoFactorTablesMigration extends Migration
{
    public function up(): void
    {
        $this->table('two_factor_credentials')
            ->addColumn('subject', 'string', ['nullable' => false, 'size' => 191])
            ->addColumn('totp_secret', 'text', ['nullable' => true, 'defaultValue' => null])
            ->addColumn('totp_confirmed_at', 'bigInteger', ['nullable' => true, 'defaultValue' => null])
            ->addColumn('totp_last_step', 'bigInteger', ['nullable' => true, 'defaultValue' => null])
            ->addColumn('recovery_codes', 'text', ['nullable' => true, 'defaultValue' => null])
            ->addColumn('failed_attempts', 'integer', ['nullable' => false, 'defaultValue' => 0])
            ->addColumn('locked_until', 'bigInteger', ['nullable' => true, 'defaultValue' => null])
            ->addColumn('created_at', 'bigInteger', ['nullable' => false])
            ->addColumn('updated_at', 'bigInteger', ['nullable' => false])
            ->setPrimaryKeys(['subject'])
            ->create();

        $this->table('two_factor_challenges')
            ->addColumn('id', 'string', ['nullable' => false, 'size' => 64])
            ->addColumn('purpose', 'string', ['nullable' => false, 'size' => 32])
            ->addColumn('subject', 'string', ['nullable' => false, 'size' => 191])
            ->addColumn('payload', 'text', ['nullable' => false])
            ->addColumn('attempts', 'integer', ['nullable' => false, 'defaultValue' => 0])
            ->addColumn('expires_at', 'bigInteger', ['nullable' => false])
            ->addColumn('created_at', 'bigInteger', ['nullable' => false])
            ->addIndex(['subject', 'purpose'])
            ->addIndex(['expires_at'])
            ->setPrimaryKeys(['id'])
            ->create();

        $this->table('webauthn_credentials')
            ->addColumn('id', 'string', ['nullable' => false, 'size' => 64])
            ->addColumn('credential_id', 'text', ['nullable' => false])
            ->addColumn('subject', 'string', ['nullable' => false, 'size' => 191])
            ->addColumn('name', 'string', ['nullable' => false, 'size' => 100])
            ->addColumn('user_handle', 'string', ['nullable' => false, 'size' => 128])
            ->addColumn('public_key', 'text', ['nullable' => false])
            ->addColumn('counter', 'bigInteger', ['nullable' => false, 'defaultValue' => 0])
            ->addColumn('transports', 'text', ['nullable' => false])
            ->addColumn('aaguid', 'string', ['nullable' => false, 'size' => 36])
            ->addColumn('attestation_type', 'string', ['nullable' => false, 'size' => 32])
            ->addColumn('backup_eligible', 'boolean', ['nullable' => true, 'defaultValue' => null])
            ->addColumn('backup_status', 'boolean', ['nullable' => true, 'defaultValue' => null])
            ->addColumn('uv_initialized', 'boolean', ['nullable' => true, 'defaultValue' => null])
            ->addColumn('created_at', 'bigInteger', ['nullable' => false])
            ->addColumn('last_used_at', 'bigInteger', ['nullable' => true, 'defaultValue' => null])
            ->addIndex(['subject'])
            ->setPrimaryKeys(['id'])
            ->create();
    }

    public function down(): void
    {
        $this->table('webauthn_credentials')->drop();
        $this->table('two_factor_challenges')->drop();
        $this->table('two_factor_credentials')->drop();
    }
}
