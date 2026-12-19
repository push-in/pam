<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

use Nimbus\Http\Client\ConnectionException;
use Nimbus\Http\Client\Factory;

/**
 * OAuth access tokens of a service account for one scope, by the JWT bearer grant (RFC 7523):
 * a JWT signed with the account's RSA key (RS256, `openssl_sign()`) is exchanged at the token
 * URI for an access token, kept in memory until a minute before it expires. This is the part of
 * `google/auth` that Play Integrity needs, without its Guzzle dependency.
 */
final class GoogleAccessTokens
{
    public const string PLAY_INTEGRITY_SCOPE = 'https://www.googleapis.com/auth/playintegrity';

    private ?string $token = null;

    private int $expiresAt = 0;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /** @param (\Closure(): int)|null $clock Unix seconds; `time()` by default. */
    public function __construct(
        private readonly ServiceAccount $account,
        private readonly Factory $http,
        private readonly string $scope = self::PLAY_INTEGRITY_SCOPE,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    /** @throws IntegrityException `google_auth_failed` when no token can be had. */
    public function token(): string
    {
        $now = ($this->clock)();
        if ($this->token !== null && $now < $this->expiresAt - 60) {
            return $this->token;
        }
        try {
            $response = $this->http->request()->asForm()->acceptJson()->timeout(10)->post($this->account->tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $this->assertion($now),
            ]);
        } catch (ConnectionException $failure) {
            throw new IntegrityException('google_auth_failed', 'The Google token endpoint cannot be reached.', $failure);
        }
        $token = $response->successful() ? $response->json('access_token') : null;
        $lifetime = $response->json('expires_in');
        if (!is_string($token) || $token === '') {
            throw new IntegrityException(
                'google_auth_failed',
                sprintf('The Google token endpoint answered HTTP %d without an access token.', $response->status()),
            );
        }
        $this->token = $token;
        $this->expiresAt = $now + (is_int($lifetime) && $lifetime > 0 ? $lifetime : 3600);
        return $token;
    }

    private function assertion(int $now): string
    {
        $segments = [
            self::base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)),
            self::base64Url(json_encode([
                'iss' => $this->account->clientEmail,
                'scope' => $this->scope,
                'aud' => $this->account->tokenUri,
                'iat' => $now,
                'exp' => $now + 3600,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
        ];
        $key = openssl_pkey_get_private($this->account->privateKey);
        $signature = '';
        $signed = $key !== false
            && (openssl_pkey_get_details($key)['type'] ?? null) === OPENSSL_KEYTYPE_RSA
            && openssl_sign(implode('.', $segments), $signature, $key, OPENSSL_ALGO_SHA256);
        while (openssl_error_string() !== false) {
            // Empty OpenSSL's error queue, so a later caller does not read our errors.
        }
        if (!$signed || !is_string($signature)) {
            throw new IntegrityException('google_auth_failed', 'The service account private key is not a usable RSA key.');
        }
        $segments[] = self::base64Url($signature);
        return implode('.', $segments);
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
