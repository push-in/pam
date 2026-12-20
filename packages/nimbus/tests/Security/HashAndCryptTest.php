<?php

declare(strict_types=1);

namespace Nimbus\Tests\Security;

use Nimbus\Security\Crypt;
use Nimbus\Security\DecryptException;
use Nimbus\Security\Hash;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Hash::class)]
#[CoversClass(Crypt::class)]
final class HashAndCryptTest extends TestCase
{
    public function testPasswordsHashAndVerify(): void
    {
        $hash = Hash::make('secret');
        self::assertTrue(Hash::check('secret', $hash));
        self::assertFalse(Hash::check('other', $hash));
        self::assertFalse(Hash::needsRehash($hash));
        self::assertTrue(Hash::needsRehash(password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4])));
    }

    public function testEncryptedValuesRoundTripAndRejectTampering(): void
    {
        $key = Crypt::generateKey();
        $decoded = base64_decode(substr($key, 7), true);
        self::assertIsString($decoded);
        $crypt = new Crypt($decoded);

        $payload = $crypt->encrypt('card 4242');
        self::assertStringStartsWith('v1.', $payload);
        self::assertNotSame($payload, $crypt->encrypt('card 4242'));
        self::assertSame('card 4242', $crypt->decrypt($payload));

        // Change the second-to-last character to a different one (checking
        // the last character instead left the payload intact 1 time in 64).
        $tampered = substr($payload, 0, -2) . ($payload[-2] === 'A' ? 'B' : 'A') . substr($payload, -1);
        self::assertNotSame($payload, $tampered);
        $this->expectException(DecryptException::class);
        $crypt->decrypt($tampered);
    }

    /**
     * Every use of APP_KEY (encryption, URL signing, cookies, broadcasting signatures) gets
     * at least 32 bytes: `base64:` alone used to decode to an empty key (board #928).
     */
    public function testShortAppKeysAreRefusedForEveryUse(): void
    {
        $key = getenv('APP_KEY');
        $previous = getenv('APP_PREVIOUS_KEYS');
        try {
            putenv('APP_PREVIOUS_KEYS');
            foreach (['base64:' => 0, 'base64:eA==' => 1, 'base64:' . base64_encode(str_repeat('k', 31)) => 31] as $value => $bytes) {
                putenv('APP_KEY=' . $value);
                try {
                    Crypt::keyFromEnvironment();
                    self::fail($value . ' was accepted');
                } catch (\RuntimeException $e) {
                    self::assertSame(
                        'APP_KEY must be base64:<32 random bytes>, but it decodes to ' . $bytes . ' bytes. '
                        . 'Generate one with Nimbus\\Security\\Crypt::generateKey() (pam init and pam deploy:remote --init write it to .env).',
                        $e->getMessage(),
                    );
                }
            }
            putenv('APP_KEY=x');
            try {
                Crypt::keyFromEnvironment();
                self::fail('a key without base64: was accepted');
            } catch (\RuntimeException $e) {
                self::assertStringStartsWith('APP_KEY must be set as base64:<32 random bytes>. Generate one with', $e->getMessage());
            }

            $long = random_bytes(64);
            putenv('APP_KEY=base64:' . base64_encode($long));
            self::assertSame($long, Crypt::keyFromEnvironment(), 'longer keys keep working (UrlSigner and the cookie codec accept them)');

            $current = random_bytes(32);
            putenv('APP_KEY=base64:' . base64_encode($current));
            putenv('APP_PREVIOUS_KEYS=base64:' . base64_encode(random_bytes(32)) . ', base64:eA==');
            try {
                Crypt::previousKeysFromEnvironment();
                self::fail('a 1-byte previous key was accepted');
            } catch (\RuntimeException $e) {
                self::assertSame('APP_PREVIOUS_KEYS must hold comma-separated base64:<32 random bytes> keys.', $e->getMessage());
            }
            putenv('APP_PREVIOUS_KEYS=base64:');
            $this->expectExceptionMessage('APP_PREVIOUS_KEYS must hold comma-separated base64:<32 random bytes> keys.');
            Crypt::previousKeysFromEnvironment();
        } finally {
            putenv($key === false ? 'APP_KEY' : 'APP_KEY=' . $key);
            putenv($previous === false ? 'APP_PREVIOUS_KEYS' : 'APP_PREVIOUS_KEYS=' . $previous);
        }
    }
}
