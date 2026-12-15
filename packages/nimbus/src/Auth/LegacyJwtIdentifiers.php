<?php

declare(strict_types=1);

namespace Nimbus\Auth;

use Firebase\JWT\JWT;

/**
 * Revocation identifiers of a JWT without `jti` from Nimbus 0.8.16 and earlier, which hashed the
 * whole token; `JwtCodec` now hashes the signed `header.payload`.
 *
 * @internal Implementation detail of Nimbus, excluded from the semver promise; use the public API that wraps it.
 */
final class LegacyJwtIdentifiers
{
    /**
     * Order `n` of each ECDSA curve: `r || s` and `r || n - s` both verify, and firebase/php-jwt
     * before 7.3 also accepts `r` and `s` with extra leading zero bytes or a trailing byte.
     */
    private const array ECDSA_ORDERS = [
        'ES256' => 'ffffffff00000000ffffffffffffffffbce6faada7179e84f3b9cac2fc632551',
        'ES256K' => 'fffffffffffffffffffffffffffffffebaaedce6af48a03bbfd25e8cd0364141',
        'ES384' => 'ffffffffffffffffffffffffffffffffffffffffffffffffc7634d81f4372ddf581a0db248b0a77aecec196accc52973',
    ];

    /**
     * Identifiers Nimbus 0.8.16 and earlier gave a verified token without `jti`: the hash of the
     * whole token as its issuer wrote it. A revocation stored then names that string, while the
     * same signature arrives in other encodings, so every canonical encoding is returned: the
     * base64url signature without padding bits and, for ECDSA, `r || s` and `r || n - s` at the
     * curve size.
     *
     * @return list<string>
     */
    public static function of(string $token): array
    {
        $dot = strrpos($token, '.');
        if ($dot === false) {
            return [];
        }
        $signed = substr($token, 0, $dot);
        $signature = JWT::urlsafeB64Decode(substr($token, $dot + 1));
        try {
            $header = JWT::jsonDecode(JWT::urlsafeB64Decode(strstr($signed, '.', true) ?: ''));
        } catch (\DomainException) {
            return [];
        }
        $algorithm = is_object($header) && isset($header->alg) && is_string($header->alg) ? $header->alg : '';
        $signatures = isset(self::ECDSA_ORDERS[$algorithm])
            ? self::ecdsaEncodings($signature, (string) hex2bin(self::ECDSA_ORDERS[$algorithm]))
            : [$signature];
        $identifiers = [];
        foreach ($signatures as $candidate) {
            $identifiers[] = 'jwt:' . hash('sha256', $signed . '.' . JWT::urlsafeB64Encode($candidate));
        }
        return $identifiers;
    }

    /**
     * `r || s` and `r || n - s`, each half at the curve size, split as firebase/php-jwt splits
     * the raw signature.
     *
     * @return list<string>
     */
    private static function ecdsaEncodings(string $signature, string $order): array
    {
        $size = strlen($order);
        $parts = str_split($signature, max(1, intdiv(strlen($signature), 2)));
        $r = ltrim($parts[0], "\0");
        $s = ltrim($parts[1] ?? '', "\0");
        if ($r === '' || $s === '' || strlen($r) > $size || strlen($s) > $size) {
            return [];
        }
        $r = str_pad($r, $size, "\0", STR_PAD_LEFT);
        $s = str_pad($s, $size, "\0", STR_PAD_LEFT);
        if (strcmp($s, $order) >= 0) {
            return [];
        }
        $complement = '';
        $borrow = 0;
        for ($i = $size - 1; $i >= 0; $i--) {
            $digit = ord($order[$i]) - ord($s[$i]) - $borrow;
            $borrow = $digit < 0 ? 1 : 0;
            $complement = chr($digit & 0xFF) . $complement;
        }
        return [$r . $s, $r . $complement];
    }
}
