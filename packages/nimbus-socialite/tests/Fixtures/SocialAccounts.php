<?php

declare(strict_types=1);

namespace Nimbus\Tests\Fixtures;

use Nimbus\Auth\OAuth\SocialIdentity;

/**
 * The application's storage behind ReferenceSocialUsers: a `social_identities` table with a
 * unique (provider, provider_id) pair and the user it belongs to, plus user creation.
 */
interface SocialAccounts
{
    /** The user an identity was linked to, by the provider's account id. */
    public function linkedUser(string $provider, string $providerId): ?string;

    public function link(string $provider, string $providerId, string $userId): void;

    /**
     * Creates a user for the identity and returns its identifier.
     *
     * @param string|null $email Only an address the provider vouches for; null otherwise.
     */
    public function createUser(SocialIdentity $identity, ?string $email): string;
}
