<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

use Nimbus\Auth\AuthContext;
use Nimbus\Container\Container;
use Pam\Contracts\Http\MiddlewareInterface;
use Pam\Contracts\Http\RequestHandlerInterface;
use Pam\Http\Request;
use Pam\Http\Response;
use Psr\Log\LoggerInterface;

/**
 * The `integrity:<purpose>` route middleware: a `RequireIntegrity` built from the container on
 * the first request, so a route declared before boot uses the verifiers bound at boot. On an
 * authenticated route (`->auth()` before it), a nonce issued with the principal's identifier as
 * its binding is spent only by that principal.
 *
 * @internal Registered by IntegrityServiceProvider; use `->middleware('integrity:payment')`.
 */
final class ContainerRequireIntegrity implements MiddlewareInterface
{
    private ?RequireIntegrity $middleware = null;

    public function __construct(private readonly Container $container, private readonly string $purpose)
    {
        if (preg_match('/^[a-z0-9_.-]+$/D', $purpose) !== 1) {
            throw new \InvalidArgumentException('Use the integrity middleware as integrity:<purpose>, for example integrity:payment.');
        }
    }

    public function process(Request $request, Response $response, RequestHandlerInterface $next): Response
    {
        return ($this->middleware ??= $this->build())->process($request, $response, $next);
    }

    private function build(): RequireIntegrity
    {
        $nonces = $this->get(IntegrityNonces::class);
        if (!$nonces instanceof IntegrityNonces) {
            throw new \LogicException('The integrity middleware needs IntegrityNonces: register IntegrityServiceProvider.');
        }
        $play = $this->get(PlayIntegrityVerifier::class);
        $appAttest = $this->get(AppAttestVerifier::class);
        $logger = $this->get(LoggerInterface::class);
        if (!$play instanceof PlayIntegrityVerifier && !$appAttest instanceof AppAttestVerifier) {
            throw new \LogicException(
                'The integrity middleware has no verifier: set PLAY_INTEGRITY_PACKAGE and GOOGLE_APPLICATION_CREDENTIALS, '
                . 'or APP_ATTEST_APP_ID with a database, or bind PlayIntegrityVerifier or AppAttestVerifier.',
            );
        }
        return new RequireIntegrity(
            $nonces,
            $this->purpose,
            $play instanceof PlayIntegrityVerifier ? $play : null,
            $appAttest instanceof AppAttestVerifier ? $appAttest : null,
            $logger instanceof LoggerInterface ? $logger : null,
            binding: $this->principal(...),
        );
    }

    private function principal(): ?string
    {
        $auth = $this->container->scopedValue(AuthContext::class);
        return $auth instanceof AuthContext ? $auth->principal->identifier() : null;
    }

    private function get(string $id): mixed
    {
        return $this->container->has($id) ? $this->container->get($id) : null;
    }
}
