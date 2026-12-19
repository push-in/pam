<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Pam\Contracts\Http\MiddlewareInterface;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Http\Request;
use Pam\Http\Response;
use Psr\Log\LoggerInterface;

/**
 * Lets a request through only with a valid integrity proof bound to its body:
 *
 * - Android: `X-Integrity-Token` with a Play Integrity token whose `requestHash` is
 *   `base64(SHA-256(body))`;
 * - iOS: `X-App-Attest-Key-Id` and `X-App-Attest-Assertion` with an assertion of an attested
 *   key over the body (`clientDataHash` = `SHA-256(body)`).
 *
 * The body is JSON with a nonce from `IntegrityNonces::issue($purpose)` in `$nonceField`, which is
 * spent before the proof is checked, so a request can be sent once. Anything else answers 401;
 * the reason goes to the log (never the token, the assertion, the nonce or the body).
 *
 * `$binding` returns the caller a nonce was bound to (`IntegrityNonces::issue($purpose, $binding)`),
 * for example the authenticated user; an unbound nonce is accepted from any caller, and a nonce
 * bound to someone else is refused without being spent.
 */
final readonly class RequireIntegrity implements MiddlewareInterface
{
    /** @param (\Closure(Request): ?string)|null $binding */
    public function __construct(
        private IntegrityNonces $nonces,
        private string $purpose,
        private ?PlayIntegrityVerifier $play = null,
        private ?AppAttestVerifier $appAttest = null,
        private ?LoggerInterface $logger = null,
        private string $nonceField = 'nonce',
        private ?\Closure $binding = null,
    ) {
        if ($play === null && $appAttest === null) {
            throw new \InvalidArgumentException('RequireIntegrity needs a PlayIntegrityVerifier, an AppAttestVerifier or both.');
        }
    }

    public function process(Request $request, Response $response, RequestHandlerInterface $next): Response
    {
        $body = $request->body();
        $token = $request->getHeader('x-integrity-token');
        $keyId = $request->getHeader('x-app-attest-key-id');
        $assertion = $request->getHeader('x-app-attest-assertion');
        try {
            if ($token !== null && $token !== '' && $this->play !== null) {
                $play = $this->play;
                $check = static fn (): mixed => $play->verify($token, base64_encode(hash('sha256', $body, true)));
            } elseif ($keyId !== null && $keyId !== '' && $assertion !== null && $assertion !== '' && $this->appAttest !== null) {
                $appAttest = $this->appAttest;
                $check = static fn (): mixed => $appAttest->assert($keyId, $assertion, $body);
            } else {
                throw new IntegrityException('missing_proof', 'The request carries no integrity proof.');
            }
            $decoded = json_decode($body, true, 32);
            $nonce = is_array($decoded) ? ($decoded[$this->nonceField] ?? null) : null;
            $binding = $this->binding === null ? null : ($this->binding)($request);
            if (!is_string($nonce) || !$this->nonces->consume($nonce, $this->purpose, $binding)) {
                throw new IntegrityException('invalid_nonce', 'The request nonce is missing, unknown, expired or used.');
            }
            $check();
        } catch (IntegrityException $refusal) {
            $this->logger?->warning('Integrity check refused a request: {reason}.', [
                'reason' => $refusal->reason,
                'purpose' => $this->purpose,
                'method' => $request->method,
                'path' => $request->path,
            ]);
            throw new HttpException(401, ProblemCode::Unauthenticated, 'The request failed the integrity check.');
        }
        return $next->handle($request, $response);
    }
}
