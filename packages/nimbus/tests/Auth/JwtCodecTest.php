<?php

declare(strict_types=1);

namespace Nimbus\Tests\Auth;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use Nimbus\Auth\JwtAuthenticator;
use Nimbus\Auth\JwtCodec;
use Nimbus\Auth\MemoryTokenRevocationStore;
use Pam\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(JwtCodec::class)]
#[CoversClass(JwtAuthenticator::class)]
final class JwtCodecTest extends TestCase
{
    private const string SECRET = 'a-very-long-secret-of-at-least-32-bytes';

    public function testHmacTokensCarryScopesAndAreValidatedStrictly(): void
    {
        $codec = JwtCodec::hmac(self::SECRET, 'https://auth.test', 'api');
        $token = $codec->issue('user-1', ['products:read', 'products:write'], 600, ['tenant' => 'acme', 'sub' => 'ignored']);

        $principal = $codec->verify($token);
        self::assertNotNull($principal);
        self::assertSame('user-1', $principal->identifier());
        self::assertTrue($principal->can('products:write'));
        self::assertFalse($principal->can('orders:read'));

        self::assertNull(JwtCodec::hmac(self::SECRET, 'https://auth.test', 'other')->verify($token));
        self::assertNull(JwtCodec::hmac(self::SECRET, 'https://evil.test', 'api')->verify($token));
        self::assertNull(JwtCodec::hmac(str_repeat('x', 32), 'https://auth.test', 'api')->verify($token));
        self::assertNull($codec->verify($token . 'x'));
        self::assertNull($codec->verify('not.a.jwt'));
    }

    public function testUnsignedExpiredAndExpLessTokensAreRejected(): void
    {
        $codec = JwtCodec::hmac(self::SECRET, 'iss', 'aud');
        $claims = ['iss' => 'iss', 'aud' => 'aud', 'sub' => 'user-1', 'scope' => '*'];
        $none = rtrim(strtr(base64_encode('{"alg":"none","typ":"JWT"}'), '+/', '-_'), '=')
            . '.' . rtrim(strtr(base64_encode((string) json_encode($claims + ['exp' => time() + 60])), '+/', '-_'), '=') . '.';

        self::assertNull($codec->verify($none));
        self::assertNull($codec->verify(JWT::encode($claims + ['exp' => time() - 10], self::SECRET, 'HS256', 'primary')));
        self::assertNull($codec->verify(JWT::encode($claims, self::SECRET, 'HS256', 'primary')));
        self::assertNull($codec->verify(JWT::encode($claims + ['exp' => time() + 60], str_repeat('s', 64), 'HS512', 'primary')));
        self::assertNull($codec->verify(JWT::encode($claims + ['exp' => time() + 60], self::SECRET, 'HS256')), 'kid is required');
        self::assertNotNull($codec->verify(JWT::encode($claims + ['exp' => time() + 60, 'aud' => ['x', 'aud']], self::SECRET, 'HS256', 'primary')));
    }

    public function testRs256AndEs256KeyPairs(): void
    {
        foreach ([['RS256', ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]],
            ['ES256', ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']]] as [$algorithm, $options]) {
            [$private, $public] = self::keyPair($options);
            $codec = JwtCodec::asymmetric($public, $private, 'iss', 'aud', $algorithm, 'k1');
            $token = $codec->issue('user-2', ['orders.read']);

            $verifier = JwtCodec::asymmetric($public, null, 'iss', 'aud', $algorithm, 'k1');
            self::assertSame('user-2', $verifier->verify($token)?->identifier(), $algorithm);
            [, $otherPublic] = self::keyPair($options);
            self::assertNull(JwtCodec::asymmetric($otherPublic, null, 'iss', 'aud', $algorithm)->verify($token));
        }
        // An RSA public key used as an HMAC secret (algorithm confusion) never verifies.
        [$private, $public] = self::keyPair(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $forged = JWT::encode(['iss' => 'iss', 'aud' => 'aud', 'sub' => 'x', 'exp' => time() + 60], $public, 'HS256', 'primary');
        self::assertNull(JwtCodec::asymmetric($public, $private, 'iss', 'aud')->verify($forged));

        $this->expectException(\LogicException::class);
        JwtCodec::asymmetric($public, null, 'iss', 'aud')->issue('x', []);
    }

    public function testJwksVerification(): void
    {
        [$private, $public] = self::keyPair(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $details = openssl_pkey_get_details(openssl_pkey_get_public($public) ?: throw new \RuntimeException());
        self::assertIsArray($details);
        $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $jwks = ['keys' => [[
            'kty' => 'RSA',
            'kid' => 'idp-1',
            'alg' => 'RS256',
            'use' => 'sig',
            'n' => $encode($details['rsa']['n']),
            'e' => $encode($details['rsa']['e']),
        ]]];
        $token = JwtCodec::asymmetric($public, $private, 'https://idp.test', 'api', 'RS256', 'idp-1')->issue('user-3', ['a']);

        $principal = JwtCodec::fromJwks($jwks, 'https://idp.test', 'api')->verify($token);
        self::assertSame('user-3', $principal?->identifier());
        $unknownKid = JwtCodec::asymmetric($public, $private, 'https://idp.test', 'api', 'RS256', 'idp-2')->issue('user-3', ['a']);
        self::assertNull(JwtCodec::fromJwks($jwks, 'https://idp.test', 'api')->verify($unknownKid));
    }

    public function testTheAuthenticatorHonoursRevocation(): void
    {
        $codec = JwtCodec::hmac(self::SECRET, 'iss', 'aud');
        $revocations = new MemoryTokenRevocationStore();
        $authenticator = new JwtAuthenticator($codec, $revocations);
        $token = $codec->issue('user-1', ['*']);
        $request = new Request('GET', '/', [], ['authorization' => ["Bearer {$token}"]], '');

        $principal = $authenticator->authenticate($request);
        self::assertNotNull($principal);
        self::assertNull($authenticator->authenticate(new Request('GET', '/', [], [], '')));
        $revocations->revoke($codec->verify($token)->tokenIdentifier ?? '', time() + 900);
        self::assertNull($authenticator->authenticate($request));
    }

    public function testAJwtWithoutJtiKeepsOneIdentifierForEveryEncodingOfItsSignature(): void
    {
        $codec = JwtCodec::hmac(self::SECRET, 'iss', 'aud');
        $token = self::withoutJti(self::SECRET, 'HS256');
        $identifier = $codec->verify($token)?->tokenIdentifier;
        self::assertIsString($identifier);
        self::assertStringStartsWith('jwt:', $identifier);

        $padding = self::withPaddingBits($token);
        self::assertNotSame($token, $padding);
        self::assertSame($identifier, $codec->verify($padding)?->tokenIdentifier, 'non-zero padding bits');
        self::assertNotSame($identifier, $codec->verify(self::withoutJti(self::SECRET, 'HS256', 'user-2'))?->tokenIdentifier);

        // Characters outside the base64url alphabet are refused, not skipped.
        $position = strrpos($token, '.') + 5;
        self::assertNull($codec->verify(substr($token, 0, $position) . '*' . substr($token, $position)));
        self::assertNull($codec->verify(substr($token, 0, 3) . '+' . substr($token, 3)));
        self::assertNull($codec->verify($token . '='));

        foreach (['ES256' => 'prime256v1', 'ES384' => 'secp384r1'] as $algorithm => $curve) {
            [$private, $public] = self::keyPair(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curve]);
            $verifier = JwtCodec::asymmetric($public, null, 'iss', 'aud', $algorithm);
            $token = self::withoutJti($private, $algorithm);
            $identifier = $verifier->verify($token)?->tokenIdentifier;
            self::assertIsString($identifier, $algorithm);

            $complement = self::withComplementS($token, $algorithm);
            self::assertNotSame($token, $complement);
            self::assertSame($identifier, $verifier->verify($complement)?->tokenIdentifier, "{$algorithm} with s = n - s");
            // firebase/php-jwt 7.3 refuses an R || S of the wrong length; 7.2 and earlier trim and
            // split it. Either way the variant never gets an identifier of its own.
            $lengthVariant = self::refusesWrongSignatureLength() ? null : $identifier;
            $zeros = self::withZeroPaddedHalves($token);
            self::assertSame($lengthVariant, $verifier->verify($zeros)?->tokenIdentifier, "{$algorithm} with zero-padded r and s");
            $trailing = self::withTrailingByte($token);
            self::assertSame($lengthVariant, $verifier->verify($trailing)?->tokenIdentifier, "{$algorithm} with a trailing byte");
        }
    }

    public function testRevokingAJwtWithoutJtiRevokesEveryEncodingOfIt(): void
    {
        [$private, $public] = self::keyPair(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $codec = JwtCodec::asymmetric($public, null, 'iss', 'aud', 'ES256');
        $revocations = new MemoryTokenRevocationStore();
        $authenticator = new JwtAuthenticator($codec, $revocations);
        $token = self::withoutJti($private, 'ES256');
        $variants = [$token, self::withPaddingBits($token), self::withComplementS($token, 'ES256')];
        $other = self::withoutJti($private, 'ES256', 'user-2');

        foreach ($variants as $variant) {
            self::assertNotNull($authenticator->authenticate(self::bearer($variant)));
        }
        $revocations->revoke($codec->verify($token)->tokenIdentifier ?? '', time() + 900);
        foreach ($variants as $index => $variant) {
            self::assertNull($authenticator->authenticate(self::bearer($variant)), "variant {$index}");
        }
        self::assertNotNull($authenticator->authenticate(self::bearer($other)));
    }

    public function testRevocationsStoredUnderTheWholeTokenStillApply(): void
    {
        $codec = JwtCodec::hmac(self::SECRET, 'iss', 'aud');
        $revocations = new MemoryTokenRevocationStore();
        $authenticator = new JwtAuthenticator($codec, $revocations);
        $token = self::withoutJti(self::SECRET, 'HS256');
        $other = self::withoutJti(self::SECRET, 'HS256', 'user-2');

        // The identifier Nimbus 0.8.16 and earlier gave a JWT without `jti`: the whole token as
        // its issuer wrote it. Re-encoding the signature does not escape that revocation.
        $revocations->revoke('jwt:' . hash('sha256', $token), time() + 900);
        self::assertNull($authenticator->authenticate(self::bearer($token)));
        self::assertNull($authenticator->authenticate(self::bearer(self::withPaddingBits($token))), 'padding bits');
        self::assertNotNull($authenticator->authenticate(self::bearer($other)));

        foreach (['ES256' => 'prime256v1', 'ES384' => 'secp384r1'] as $algorithm => $curve) {
            [$private, $public] = self::keyPair(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curve]);
            $verifier = JwtCodec::asymmetric($public, null, 'iss', 'aud', $algorithm);
            $ecdsa = new JwtAuthenticator($verifier, $revocations);
            $token = self::withoutJti($private, $algorithm);
            $complement = self::withComplementS($token, $algorithm);
            $variants = [$token, $complement];
            if ($algorithm === 'ES256') {
                // 64 bytes leave 2 padding bits in the last character; 96 bytes (ES384) leave none.
                $variants[] = self::withPaddingBits($token);
                $variants[] = self::withPaddingBits($complement);
            }
            $lengthVariants = [
                self::withZeroPaddedHalves($token),
                self::withZeroPaddedHalves($complement),
                self::withTrailingByte($token),
            ];
            if (self::refusesWrongSignatureLength()) {
                foreach ($lengthVariants as $index => $variant) {
                    self::assertNull($ecdsa->authenticate(self::bearer($variant)), "{$algorithm} length variant {$index}");
                }
            } else {
                array_push($variants, ...$lengthVariants);
            }
            foreach ($variants as $index => $variant) {
                self::assertNotNull($ecdsa->authenticate(self::bearer($variant)), "{$algorithm} variant {$index} before");
            }
            // Revoked under the complement too: the issuer may have written either `s`.
            foreach ([$token, $complement] as $revoked) {
                $store = new MemoryTokenRevocationStore();
                $store->revoke('jwt:' . hash('sha256', $revoked), time() + 900);
                $ecdsa = new JwtAuthenticator($verifier, $store);
                foreach ($variants as $index => $variant) {
                    self::assertNull($ecdsa->authenticate(self::bearer($variant)), "{$algorithm} variant {$index}");
                }
                self::assertNotNull($ecdsa->authenticate(self::bearer(self::withoutJti($private, $algorithm, 'user-2'))));
            }
        }

        // A token with `jti` is looked up by its `jti` only.
        $issued = $codec->issue('user-1', ['*']);
        $revocations->revoke('jwt:' . hash('sha256', $issued), time() + 900);
        self::assertNotNull($authenticator->authenticate(self::bearer($issued)));
    }

    public function testConfigurationErrors(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        JwtCodec::hmac('short', 'iss', 'aud');
    }

    /** A token as an external issuer signs it: no `jti`. */
    private static function withoutJti(string $key, string $algorithm, string $subject = 'user-1'): string
    {
        $claims = ['iss' => 'iss', 'aud' => 'aud', 'sub' => $subject, 'exp' => time() + 600, 'scope' => 'orders:read'];
        return JWT::encode($claims, $key, $algorithm, 'primary');
    }

    /**
     * Whether the installed firebase/php-jwt refuses an ECDSA signature that is not exactly R || S
     * (7.3 and later) instead of trimming leading zeros and ignoring trailing bytes.
     */
    private static function refusesWrongSignatureLength(): bool
    {
        static $refuses = null;
        if ($refuses === null) {
            [$private, $public] = self::keyPair(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            try {
                JWT::decode(self::withTrailingByte(JWT::encode(['sub' => 'probe'], $private, 'ES256')), new Key($public, 'ES256'));
                $refuses = false;
            } catch (SignatureInvalidException) {
                $refuses = true;
            }
        }
        return $refuses;
    }

    /** The same signature with the unused low bits of its last base64url character set. */
    private static function withPaddingBits(string $token): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
        $signatureLength = strlen($token) - strrpos($token, '.') - 1;
        $unusedBits = [0 => 0, 2 => 4, 3 => 2][$signatureLength % 4];
        self::assertGreaterThan(0, $unusedBits, 'the signature has padding bits');
        $last = strpos($alphabet, $token[-1]);
        self::assertIsInt($last);
        return substr($token, 0, -1) . $alphabet[$last | ((1 << $unusedBits) - 1)];
    }

    /** The other valid ECDSA signature of the same content: `r || n - s`. */
    private static function withComplementS(string $token, string $algorithm): string
    {
        $order = [
            'ES256' => 'FFFFFFFF00000000FFFFFFFFFFFFFFFFBCE6FAADA7179E84F3B9CAC2FC632551',
            'ES384' => 'FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFC7634D81F4372DDF581A0DB248B0A77AECEC196ACCC52973',
        ][$algorithm];
        $dot = (int) strrpos($token, '.');
        $signature = JWT::urlsafeB64Decode(substr($token, $dot + 1));
        $size = intdiv(strlen($signature), 2);
        self::assertSame(strlen($order) / 2, $size);
        $n = (string) hex2bin($order);
        $s = substr($signature, $size);
        $complement = '';
        $borrow = 0;
        for ($i = $size - 1; $i >= 0; $i--) {
            $digit = ord($n[$i]) - ord($s[$i]) - $borrow;
            $borrow = $digit < 0 ? 1 : 0;
            $complement = chr(($digit + 256) % 256) . $complement;
        }
        self::assertSame(0, $borrow);
        return substr($token, 0, $dot + 1) . JWT::urlsafeB64Encode(substr($signature, 0, $size) . $complement);
    }

    /** The same ECDSA signature with a zero byte before `r` and before `s`, which firebase/php-jwt trims. */
    private static function withZeroPaddedHalves(string $token): string
    {
        $dot = (int) strrpos($token, '.');
        $signature = JWT::urlsafeB64Decode(substr($token, $dot + 1));
        $size = intdiv(strlen($signature), 2);
        return substr($token, 0, $dot + 1)
            . JWT::urlsafeB64Encode("\0" . substr($signature, 0, $size) . "\0" . substr($signature, $size));
    }

    /** The same ECDSA signature with one byte appended: firebase/php-jwt splits it as `r`, `s` and the ignored rest. */
    private static function withTrailingByte(string $token): string
    {
        $dot = (int) strrpos($token, '.');
        return substr($token, 0, $dot + 1) . JWT::urlsafeB64Encode(JWT::urlsafeB64Decode(substr($token, $dot + 1)) . "\x7f");
    }

    private static function bearer(string $token): Request
    {
        return new Request('GET', '/', [], ['authorization' => ["Bearer {$token}"]], '');
    }

    /**
     * @param array<string, mixed> $options
     * @return array{string, string}
     */
    private static function keyPair(array $options): array
    {
        $key = openssl_pkey_new($options);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $private);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::assertIsString($private);
        self::assertIsString($details['key']);
        return [$private, $details['key']];
    }
}
