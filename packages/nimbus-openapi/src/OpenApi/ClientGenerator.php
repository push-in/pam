<?php

declare(strict_types=1);

namespace Nimbus\OpenApi;

/**
 * Minimal client stubs (TypeScript, Kotlin, Swift) for the operations of an OpenAPI document:
 * one method per operation that builds the path and hands method, path and body to a
 * `request` function the application provides (HTTP, auth, decoding). For typed clients, run a
 * community generator on `/docs/openapi.json` (docs/nimbus/openapi.md).
 *
 * Path parameters are encoded as one path segment: everything but the RFC 3986 unreserved
 * characters is percent-encoded (`/` becomes `%2F`, a space `%20`). An empty value (the
 * router would match the collection's static route) and `.` or `..` (a URL resolver reads them
 * as dot segments) are refused. An operation with a `requestBody` takes
 * a `body`, passed as the third argument of `request` (absent or null otherwise).
 */
final readonly class ClientGenerator
{
    /** The operations of a path item (OpenAPI 3.1); its other keys (parameters, servers...) are not. */
    private const array METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    /** @param array<string, mixed> $document */
    public function __construct(private array $document)
    {
    }

    public function generate(ClientLanguage $language): string
    {
        $operations = $this->operations();
        return match ($language) {
            ClientLanguage::TypeScript => $this->typescript($operations),
            ClientLanguage::Kotlin => $this->kotlin($operations),
            ClientLanguage::Swift => $this->swift($operations),
        };
    }

    /** @return list<array{id: string, method: string, path: string, parameters: list<string>, body: bool}> */
    private function operations(): array
    {
        $result = [];
        $paths = $this->document['paths'] ?? [];
        if (!is_array($paths)) {
            return [];
        }
        foreach ($paths as $path => $methods) {
            if (!is_string($path) || !is_array($methods)) {
                continue;
            }
            foreach ($methods as $method => $operation) {
                // Only a known method reaches the generated source (it is written there as is).
                if (!is_string($method) || !in_array($method, self::METHODS, true)
                    || !is_array($operation) || !is_string($operation['operationId'] ?? null)) {
                    continue;
                }
                preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $path, $matches);
                $parameters = array_values(array_unique($matches[1]));
                $result[] = [
                    'id' => self::identifier($operation['operationId']),
                    'method' => strtoupper($method),
                    'path' => $path,
                    'parameters' => $parameters,
                    'body' => is_array($operation['requestBody'] ?? null),
                ];
            }
        }
        return $result;
    }

    /** @param list<array{id: string, method: string, path: string, parameters: list<string>, body: bool}> $operations */
    private function typescript(array $operations): string
    {
        $methods = array_map(
            static function (array $operation): string {
                $arguments = array_map(static fn (string $parameter): string => "{$parameter}: string | number", $operation['parameters']);
                if ($operation['body']) {
                    $arguments[] = 'body: unknown';
                }
                return sprintf(
                    '  %s = (%s) => this.request(\'%s\', `%s`%s);',
                    $operation['id'],
                    implode(', ', $arguments),
                    $operation['method'],
                    self::typescriptPath($operation['path'], $operation['parameters']),
                    $operation['body'] ? ', body' : '',
                );
            },
            $operations,
        );
        return "/** One path segment: percent-encoded, never a dot segment. */\n"
            . "const pathSegment = (value: string | number): string => {\n"
            . "  const text = String(value);\n"
            . "  if (text === '' || text === '.' || text === '..') {\n"
            . "    throw new Error('Invalid path segment');\n"
            . "  }\n"
            . "  return encodeURIComponent(text).replace(/[!'()*]/g, (c) => '%' + c.charCodeAt(0).toString(16).toUpperCase());\n"
            . "};\n\n"
            . "export type PamApiRequest = (method: string, path: string, body?: unknown) => Promise<unknown>;\n\n"
            . "export class PamApiClient {\n"
            . "  private readonly request: PamApiRequest;\n\n"
            . "  constructor(request: PamApiRequest) {\n"
            . "    this.request = request;\n"
            . "  }\n\n"
            . implode("\n", $methods) . "\n}\n";
    }

    /** @param list<array{id: string, method: string, path: string, parameters: list<string>, body: bool}> $operations */
    private function kotlin(array $operations): string
    {
        $methods = array_map(
            static function (array $operation): string {
                $arguments = array_map(static fn (string $parameter): string => "{$parameter}: String", $operation['parameters']);
                if ($operation['body']) {
                    $arguments[] = 'body: Any?';
                }
                return sprintf(
                    '    suspend fun %s(%s) = request("%s", "%s", %s)',
                    $operation['id'],
                    implode(', ', $arguments),
                    $operation['method'],
                    self::kotlinPath($operation['path'], $operation['parameters']),
                    $operation['body'] ? 'body' : 'null',
                );
            },
            $operations,
        );
        return "class PamApiClient(private val request: suspend (String, String, Any?) -> Any?) {\n"
            . "    /** One path segment: RFC 3986 unreserved characters kept, the rest percent-encoded. */\n"
            . "    private fun segment(value: String): String {\n"
            . "        require(value != \"\" && value != \".\" && value != \"..\") { \"Invalid path segment\" }\n"
            . "        val bytes = try {\n"
            . "            Charsets.UTF_8.newEncoder()\n"
            . "                .onMalformedInput(java.nio.charset.CodingErrorAction.REPORT)\n"
            . "                .onUnmappableCharacter(java.nio.charset.CodingErrorAction.REPORT)\n"
            . "                .encode(java.nio.CharBuffer.wrap(value))\n"
            . "        } catch (error: java.nio.charset.CharacterCodingException) {\n"
            . "            throw IllegalArgumentException(\"Invalid path segment\", error)\n"
            . "        }\n"
            . "        val encoded = StringBuilder()\n"
            . "        while (bytes.hasRemaining()) {\n"
            . "            val byte = bytes.get()\n"
            . "            val c = byte.toInt() and 0xff\n"
            . "            if (c in 0x30..0x39 || c in 0x41..0x5a || c in 0x61..0x7a || c == 0x2d || c == 0x2e || c == 0x5f || c == 0x7e) {\n"
            . "                encoded.append(c.toChar())\n"
            . "            } else {\n"
            . "                encoded.append('%').append(HEX[c shr 4]).append(HEX[c and 0x0f])\n"
            . "            }\n"
            . "        }\n"
            . "        return encoded.toString()\n"
            . "    }\n\n"
            . "    private companion object {\n"
            . "        const val HEX = \"0123456789ABCDEF\"\n"
            . "    }\n\n"
            . implode("\n", $methods) . "\n}\n";
    }

    /** @param list<array{id: string, method: string, path: string, parameters: list<string>, body: bool}> $operations */
    private function swift(array $operations): string
    {
        $methods = array_map(
            static function (array $operation): string {
                $arguments = array_map(static fn (string $parameter): string => "{$parameter}: String", $operation['parameters']);
                if ($operation['body']) {
                    $arguments[] = 'body: (any Encodable)?';
                }
                return sprintf(
                    '    func %s(%s) async throws -> Any { try await request("%s", %s, %s) }',
                    $operation['id'],
                    implode(', ', $arguments),
                    $operation['method'],
                    self::swiftPath($operation['path'], $operation['parameters']),
                    $operation['body'] ? 'body' : 'nil',
                );
            },
            $operations,
        );
        return "import Foundation\n\n"
            . "struct PamApiClient {\n"
            . "    let request: (String, String, (any Encodable)?) async throws -> Any\n\n"
            . "    /// RFC 3986 unreserved characters: a path parameter stays one segment.\n"
            . "    private static let segmentAllowed = CharacterSet(charactersIn: \"ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~\")\n\n"
            . "    private func segment(_ value: String) throws -> String {\n"
            . "        guard !value.isEmpty, value != \".\", value != \"..\", let encoded = value.addingPercentEncoding(withAllowedCharacters: Self.segmentAllowed) else {\n"
            . "            throw URLError(.badURL)\n"
            . "        }\n"
            . "        return encoded\n"
            . "    }\n\n"
            . implode("\n", $methods) . "\n}\n";
    }

    private static function identifier(string $value): string
    {
        $identifier = preg_replace('/[^A-Za-z0-9_]/', '_', $value) ?? 'operation';
        return preg_match('/^[A-Za-z_]/', $identifier) === 1 ? $identifier : '_' . $identifier;
    }

    /** @param list<string> $parameters */
    private static function typescriptPath(string $path, array $parameters): string
    {
        $path = str_replace(['\\', '`', '${'], ['\\\\', '\\`', '\\${'], $path);
        foreach ($parameters as $parameter) {
            $path = str_replace("{{$parameter}}", "\${pathSegment({$parameter})}", $path);
        }
        return $path;
    }

    /** @param list<string> $parameters */
    private static function kotlinPath(string $path, array $parameters): string
    {
        $path = str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $path);
        foreach ($parameters as $parameter) {
            $path = str_replace("{{$parameter}}", "\${segment({$parameter})}", $path);
        }
        return $path;
    }

    /**
     * A string expression: literal parts and `segment(...)` calls joined with `+`, so the
     * `try` of the call covers each segment.
     *
     * @param list<string> $parameters
     */
    private static function swiftPath(string $path, array $parameters): string
    {
        $parts = preg_split('/(\{[A-Za-z_][A-Za-z0-9_]*\})/', $path, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $expression = [];
        foreach ($parts as $part) {
            $name = substr($part, 1, -1);
            if (str_starts_with($part, '{') && in_array($name, $parameters, true)) {
                $expression[] = "segment({$name})";
            } else {
                $expression[] = '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $part) . '"';
            }
        }
        return $expression === [] ? '""' : implode(' + ', $expression);
    }
}
