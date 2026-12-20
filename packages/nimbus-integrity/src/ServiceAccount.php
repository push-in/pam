<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

/**
 * The Google Cloud service account that decodes Play Integrity tokens: the JSON key file from
 * the Cloud console (`type: service_account`). Only the client email, the private key and the
 * token URI are read. The private key never leaves the process: it signs the OAuth assertion.
 */
final readonly class ServiceAccount
{
    public const string TOKEN_URI = 'https://oauth2.googleapis.com/token';

    public function __construct(
        public string $clientEmail,
        #[\SensitiveParameter] public string $privateKey,
        public string $tokenUri = self::TOKEN_URI,
    ) {
        if ($clientEmail === '' || $privateKey === '') {
            throw new \InvalidArgumentException('The service account needs its client_email and private_key.');
        }
        if (!str_starts_with($tokenUri, 'https://')) {
            throw new \InvalidArgumentException('The service account token_uri must be an https:// URL.');
        }
    }

    /** Reads a service account JSON key. */
    public static function fromJson(#[\SensitiveParameter] string $json): self
    {
        try {
            $key = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('The service account key is not valid JSON.');
        }
        if (!is_array($key) || ($key['type'] ?? null) !== 'service_account') {
            throw new \InvalidArgumentException('The JSON is not a service account key (type service_account).');
        }
        $email = $key['client_email'] ?? null;
        $privateKey = $key['private_key'] ?? null;
        $tokenUri = $key['token_uri'] ?? self::TOKEN_URI;
        if (!is_string($email) || !is_string($privateKey) || !is_string($tokenUri)) {
            throw new \InvalidArgumentException('The service account key needs string client_email, private_key and token_uri.');
        }
        return new self($email, $privateKey, $tokenUri);
    }

    /** Reads a service account JSON key file, such as the one GOOGLE_APPLICATION_CREDENTIALS names. */
    public static function fromFile(string $path): self
    {
        $json = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new \InvalidArgumentException('The service account key file cannot be read.');
        }
        return self::fromJson($json);
    }

    public function __debugInfo(): array
    {
        return ['clientEmail' => $this->clientEmail, 'tokenUri' => $this->tokenUri];
    }
}
