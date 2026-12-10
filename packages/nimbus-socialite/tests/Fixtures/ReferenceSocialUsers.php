<?php

declare(strict_types=1);

namespace Nimbus\Tests\Fixtures;

use Nimbus\Auth\AuthUserProvider;
use Nimbus\Auth\OAuth\SocialIdentity;
use Nimbus\Auth\OAuth\SocialUserResolver;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;

/**
 * Reference SocialUserResolver, the one docs/nimbus/autenticacao.md shows.
 *
 * - An identity is found by the provider's account id, never by its e-mail.
 * - It joins an existing account by e-mail only when the provider verified the address, the
 *   provider is trusted for the address's domain, and the account verified it too. Otherwise
 *   the address could belong to someone else: linking would hand that account over.
 * - A new account only keeps an e-mail the provider vouches for.
 */
final readonly class ReferenceSocialUsers implements SocialUserResolver
{
    /**
     * @param array<string, list<string>> $emailAuthorities Per provider, the e-mail domains it is
     *     trusted to verify (`'*'` for any), e.g. `['google' => ['*'], 'microsoft' => ['example.com']]`.
     */
    public function __construct(
        private AuthUserProvider $users,
        private SocialAccounts $accounts,
        private array $emailAuthorities,
    ) {
    }

    public function resolve(SocialIdentity $identity): string
    {
        $linked = $this->accounts->linkedUser($identity->provider, $identity->id);
        if ($linked !== null) {
            return $linked;
        }

        $email = $this->vouchedEmail($identity);
        $existing = $identity->email === null ? null : $this->users->findByEmail($identity->email);
        if ($existing !== null) {
            if ($email === null || !$existing->hasVerifiedEmail()) {
                throw new HttpException(
                    409,
                    ProblemCode::Conflict,
                    'An account already uses this e-mail address. Sign in to it and link the provider from there.',
                );
            }
            $userId = $existing->authIdentifier();
        } else {
            $userId = $this->accounts->createUser($identity, $email);
        }
        $this->accounts->link($identity->provider, $identity->id, $userId);

        return $userId;
    }

    private function vouchedEmail(SocialIdentity $identity): ?string
    {
        $email = $identity->email;
        if ($email === null || !$identity->emailVerified) {
            return null;
        }
        $at = strrpos($email, '@');
        $domain = $at === false ? '' : strtolower(substr($email, $at + 1));
        $domains = $this->emailAuthorities[$identity->provider] ?? [];

        return $domain !== '' && (in_array('*', $domains, true) || in_array($domain, $domains, true))
            ? $email
            : null;
    }
}
