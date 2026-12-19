<?php

declare(strict_types=1);

namespace Nimbus\Http;

enum ProblemCode: int
{
    /** Where every problem `type` points (RFC 9457): one documentation page per code. */
    public const string TYPE_BASE = 'https://pamphp.com/problems/';

    case ValidationFailed = 1;
    case Unauthenticated = 2;
    case Forbidden = 3;
    case NotFound = 4;
    case Conflict = 5;
    case RateLimited = 6;
    case Timeout = 7;
    case InternalError = 8;
    case MethodNotAllowed = 9;
    case InvalidSignature = 10;
    case PayloadTooLarge = 11;
    case UnsupportedMediaType = 12;
    case CsrfTokenMismatch = 13;
    case ServiceUnavailable = 14;

    /** The stable name of the problem's page, such as `not-found`. */
    public function slug(): string
    {
        return match ($this) {
            self::ValidationFailed => 'validation-failed',
            self::Unauthenticated => 'unauthenticated',
            self::Forbidden => 'forbidden',
            self::NotFound => 'not-found',
            self::Conflict => 'conflict',
            self::RateLimited => 'rate-limited',
            self::Timeout => 'timeout',
            self::InternalError => 'internal-error',
            self::MethodNotAllowed => 'method-not-allowed',
            self::InvalidSignature => 'invalid-signature',
            self::PayloadTooLarge => 'payload-too-large',
            self::UnsupportedMediaType => 'unsupported-media-type',
            self::CsrfTokenMismatch => 'csrf-token-mismatch',
            self::ServiceUnavailable => 'service-unavailable',
        };
    }

    /**
     * The problem's RFC 9457 `type`: TYPE_BASE, the slug and a slash, the
     * address pamphp.com serves the page at without a redirect.
     */
    public function type(): string
    {
        return self::TYPE_BASE . $this->slug() . '/';
    }
}
