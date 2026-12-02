<?php

declare(strict_types=1);

namespace Nimbus\Tests\TwoFactor;

/**
 * A passkey authenticator in software for the tests: an ES256 key, `none` attestation and
 * assertions signed with openssl, encoded in the WebAuthn JSON the browser sends.
 */
final class SoftwareAuthenticator
{
    public readonly string $credentialId;

    private \OpenSSLAsymmetricKey $key;

    private int $counter = 0;

    private string $userHandle = '';

    public function __construct(private readonly string $rpId, private readonly string $origin)
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new \RuntimeException('openssl cannot create an EC key.');
        }
        $this->key = $key;
        $this->credentialId = random_bytes(16);
    }

    /** @param array<string, mixed> $options The creation options of the server. */
    public function create(array $options): string
    {
        $user = is_array($options['user'] ?? null) ? $options['user'] : [];
        $this->userHandle = self::decode(is_string($user['id'] ?? null) ? $user['id'] : '');
        $clientData = $this->clientData('webauthn.create', $options);
        $details = openssl_pkey_get_details($this->key);
        $ec = is_array($details) && is_array($details['ec'] ?? null) ? $details['ec'] : [];
        $x = str_pad(is_string($ec['x'] ?? null) ? $ec['x'] : '', 32, "\0", STR_PAD_LEFT);
        $y = str_pad(is_string($ec['y'] ?? null) ? $ec['y'] : '', 32, "\0", STR_PAD_LEFT);
        $cose = self::map([[self::int(1), self::int(2)], [self::int(3), self::int(-7)], [self::int(-1), self::int(1)], [self::int(-2), self::bytes($x)], [self::int(-3), self::bytes($y)]]);
        $authData = hash('sha256', $this->rpId, true) . chr(0x45) . pack('N', $this->counter)
            . str_repeat("\0", 16) . pack('n', strlen($this->credentialId)) . $this->credentialId . $cose;
        $attestation = self::map([
            [self::text('fmt'), self::text('none')],
            [self::text('attStmt'), self::map([])],
            [self::text('authData'), self::bytes($authData)],
        ]);
        return json_encode([
            'id' => self::encode($this->credentialId),
            'rawId' => self::encode($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::encode($clientData),
                'attestationObject' => self::encode($attestation),
                'transports' => ['internal'],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $options The request options of the server. */
    public function get(array $options, ?string $credentialId = null): string
    {
        $this->counter++;
        $clientData = $this->clientData('webauthn.get', $options);
        $authData = hash('sha256', $this->rpId, true) . chr(0x05) . pack('N', $this->counter);
        openssl_sign($authData . hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);
        $id = $credentialId ?? $this->credentialId;
        return json_encode([
            'id' => self::encode($id),
            'rawId' => self::encode($id),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::encode($clientData),
                'authenticatorData' => self::encode($authData),
                'signature' => self::encode(is_string($signature) ? $signature : ''),
                'userHandle' => self::encode($this->userHandle),
            ],
        ], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $options */
    private function clientData(string $type, array $options): string
    {
        return json_encode([
            'type' => $type,
            'challenge' => is_string($options['challenge'] ?? null) ? $options['challenge'] : '',
            'origin' => $this->origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private static function head(int $major, int $length): string
    {
        return match (true) {
            $length < 24 => chr($major << 5 | $length),
            $length < 256 => chr($major << 5 | 24) . chr($length),
            default => chr($major << 5 | 25) . pack('n', $length),
        };
    }

    private static function int(int $value): string
    {
        return $value >= 0 ? self::head(0, $value) : self::head(1, -1 - $value);
    }

    private static function bytes(string $value): string
    {
        return self::head(2, strlen($value)) . $value;
    }

    private static function text(string $value): string
    {
        return self::head(3, strlen($value)) . $value;
    }

    /** @param list<array{string, string}> $pairs */
    private static function map(array $pairs): string
    {
        return self::head(5, count($pairs)) . implode('', array_map(static fn (array $pair): string => $pair[0] . $pair[1], $pairs));
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), true);
    }
}
