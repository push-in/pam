<?php

declare(strict_types=1);

namespace Nimbus\Validation;

use Pam\Http\Request;

/**
 * Decodes a request body that must be a JSON object, for `FormRequest`, `Input` and the
 * auth routes. A body that does not decode (syntax, invalid UTF-8, depth above 512) or that
 * is not an object (a scalar or a non-empty list) is a client error: `ValidationException`,
 * a 422 with `body`, and nothing logged as an error.
 *
 * @internal
 */
final class JsonBody
{
    public const string MESSAGE = 'The request body must be a JSON object.';

    private function __construct()
    {
    }

    /** @return array<array-key, mixed> the decoded object; `[]` for an empty body */
    public static function object(Request $request): array
    {
        if ($request->body() === '') {
            return [];
        }
        try {
            $decoded = $request->json();
        } catch (\JsonException) {
            $decoded = null;
        }
        // `[]` stays accepted: with associative decoding it is also what `{}` gives.
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new ValidationException(['body' => [self::MESSAGE]]);
        }
        return $decoded;
    }
}
