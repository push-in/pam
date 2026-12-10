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
        // A list is told apart by its first character, not by `array_is_list()`: associative
        // decoding turns `{"0":"a","1":"b"}` into a list too. `[]` stays accepted, as `{}`.
        if (!is_array($decoded) || ($decoded !== [] && ltrim($request->body(), " \t\n\r")[0] === '[')) {
            throw new ValidationException(['body' => [self::MESSAGE]]);
        }
        return $decoded;
    }
}
