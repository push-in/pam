<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

/**
 * A token, an attestation, an assertion or a nonce that did not pass. `$reason` is a stable
 * snake_case value for logs and metrics (for example `request_hash_mismatch`); never show it,
 * or the message, to the client, which only needs to know that the request was refused.
 */
final class IntegrityException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
