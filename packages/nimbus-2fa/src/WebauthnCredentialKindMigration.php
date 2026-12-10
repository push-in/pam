<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor;

use Arcano\Migrations\Migration;

/**
 * Adds `webauthn_credentials.kind` (0.9.0): `passkey` for the sign-in and second-factor
 * passkeys, the value of every existing row, or `restore` for the Android restore keys of
 * `Passkeys::forRestoreKeys()`. Publish it after `create_two_factor_tables` with
 * `ArcanoMigrationManager::publish('add_webauthn_credential_kind', WebauthnCredentialKindMigration::class)`.
 */
final class WebauthnCredentialKindMigration extends Migration
{
    public function up(): void
    {
        $this->table('webauthn_credentials')
            ->addColumn('kind', 'string', ['nullable' => false, 'size' => 16, 'defaultValue' => Passkeys::KIND_PASSKEY])
            ->addIndex(['subject', 'kind'])
            ->update();
    }

    public function down(): void
    {
        $this->table('webauthn_credentials')
            ->dropIndex(['subject', 'kind'])
            ->dropColumn('kind')
            ->update();
    }
}
