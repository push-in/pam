<?php

declare(strict_types=1);

namespace Nimbus\Tests\Mcp\Support;

use Nimbus\Auth\Authenticator;
use Nimbus\Auth\Principal;
use Nimbus\Auth\TokenPrincipal;
use Pam\Http\Request;

/** `Bearer token-<name>` authenticates as <name>. */
final class TokenAuthenticator implements Authenticator
{
    public function authenticate(Request $request): ?Principal
    {
        $header = $request->getHeader('authorization') ?? '';
        if (preg_match('/^Bearer token-([a-z]+)$/D', $header, $match) !== 1) {
            return null;
        }

        return new TokenPrincipal($match[1], ['*'], 'id-' . $match[1]);
    }
}
