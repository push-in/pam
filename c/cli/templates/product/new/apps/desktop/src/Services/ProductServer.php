<?php

declare(strict_types=1);

namespace App\Services;

use Product\Contracts\ProductSnapshot;
use Product\Contracts\ProductSurface;

/** Reads the Server's `GET /api/status` and validates it through the shared contract. */
final class ProductServer
{
    public const string DEFAULT_ENDPOINT = 'http://127.0.0.1:3000/api/status';

    public static function endpoint(string|false $configured): string
    {
        $endpoint = is_string($configured) && $configured !== '' ? $configured : self::DEFAULT_ENDPOINT;
        $parts = parse_url($endpoint);
        $scheme = is_array($parts) && is_string($parts['scheme'] ?? null) ? strtolower($parts['scheme']) : null;
        $host = is_array($parts) ? ($parts['host'] ?? null) : null;
        $loopback = is_string($host) && in_array(strtolower(trim($host, '[]')), ['127.0.0.1', 'localhost', '::1'], true);
        if (!is_string($host) || ($scheme !== 'https' && !($scheme === 'http' && $loopback))) {
            throw new \RuntimeException('PAM_PRODUCT_SERVER_URL must use HTTPS or loopback HTTP.');
        }

        return $endpoint;
    }

    public function status(): ProductSnapshot
    {
        $endpoint = self::endpoint(getenv('PAM_PRODUCT_SERVER_URL'));
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => "Accept: application/json\r\n",
                'timeout' => 3,
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $body = @file_get_contents($endpoint, false, $context, 0, 65_537);
        if (!is_string($body) || strlen($body) > 65_536) {
            throw new \RuntimeException('Server is unavailable or returned too much data.');
        }
        $payload = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new \UnexpectedValueException('Server returned an invalid document.');
        }
        $snapshot = ProductSnapshot::fromArray($payload);
        if ($snapshot->surface !== ProductSurface::Server) {
            throw new \UnexpectedValueException('Server returned the wrong product surface.');
        }

        return $snapshot;
    }
}
