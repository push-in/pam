<?php

declare(strict_types=1);

namespace Nimbus\Auth;

use Pam\Http\Request;

final readonly class BearerTokenAuthenticator implements Authenticator
{
    private \Closure $clock;

    public function __construct(
        private AccessTokenVerifier $tokens,
        private ?TokenRevocationStore $revocations = null,
        ?callable $clock = null,
    ) {
        $this->clock = $clock === null ? static fn (): int => time() : \Closure::fromCallable($clock);
    }

    public function authenticate(Request $request): ?Principal
    {
        $authorization = $request->getHeader('authorization');
        if ($authorization === null || preg_match('/^Bearer ([A-Za-z0-9._-]+)$/D', $authorization, $matches) !== 1) {
            return null;
        }
        $principal = $this->tokens->verify($matches[1]);
        if ($principal === null || $this->isRevoked($principal, $matches[1])) {
            return null;
        }
        return $principal;
    }

    private function isRevoked(TokenPrincipal $principal, string $token): bool
    {
        if ($this->revocations === null) {
            return false;
        }
        $now = ($this->clock)();
        if ($this->revocations->isRevoked($principal->tokenIdentifier, $now)) {
            return true;
        }
        // Nimbus 0.8.16 and earlier keyed a JWT without `jti` by the hash of the whole token;
        // entries stored then keep revoking that token, however its signature is encoded,
        // until they expire with it.
        if (!$this->tokens instanceof JwtCodec || !str_starts_with($principal->tokenIdentifier, 'jwt:')) {
            return false;
        }
        foreach (LegacyJwtIdentifiers::of($token) as $identifier) {
            if ($this->revocations->isRevoked($identifier, $now)) {
                return true;
            }
        }
        return false;
    }
}
