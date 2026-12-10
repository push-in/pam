<?php

declare(strict_types=1);

namespace Nimbus\OpenApi;

use Nimbus\App;
use Nimbus\Http\JsonResource;
use Nimbus\Route;
use Nimbus\RouteConstraint;
use Nimbus\Router;
use Nimbus\Validation\Input;

final readonly class OpenApiGenerator
{
    public function __construct(
        private Router $router,
        private string $title = 'Nimbus API',
        private string $version = '1.0.0',
    ) {
    }

    /** The generator of an application's routes (replaces `App::openApi()` of Nimbus 0.7). */
    public static function forApp(App $app, string $title = 'Nimbus API', string $version = '1.0.0'): self
    {
        return new self($app->router(), $title, $version);
    }

    /** @return array<string, mixed> */
    public function generate(): array
    {
        $paths = [];
        $schemas = [];
        foreach ($this->router->routes() as $route) {
            if (OpenApiDocs::serves($route)) {
                continue;
            }
            $route->input ??= self::inputParameter($route);
            $paths[$route->path][strtolower($route->method)] = $this->operation($route);
            foreach ([$route->input, $route->output] as $class) {
                if ($class !== null) {
                    $schemas[self::shortName($class)] = self::classSchema($class);
                }
            }
        }
        // Every operation answers errors with the Nimbus ProblemDetailsRenderer's body.
        if ($paths !== []) {
            $schemas[self::PROBLEM] = self::problemSchema();
            if ($this->validates()) {
                $schemas[self::VALIDATION_PROBLEM] = [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/' . self::PROBLEM],
                        [
                            'type' => 'object',
                            'required' => ['errors'],
                            'properties' => [
                                'errors' => [
                                    'type' => 'object',
                                    'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']],
                                ],
                            ],
                        ],
                    ],
                ];
            }
        }
        ksort($paths, SORT_STRING);
        $document = [
            'openapi' => '3.1.0',
            'info' => ['title' => $this->title, 'version' => $this->version],
            'paths' => $paths,
        ];
        if ($schemas !== []) {
            ksort($schemas, SORT_STRING);
            $document['components'] = ['schemas' => $schemas];
        }
        return $document;
    }

    public function toJson(): string
    {
        return json_encode(
            $this->generate(),
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ) . "\n";
    }

    public function client(ClientLanguage $language): string
    {
        return (new ClientGenerator($this->generate()))->generate($language);
    }

    private const string PROBLEM = 'ProblemDetails';

    private const string VALIDATION_PROBLEM = 'ValidationProblemDetails';

    /** Whether some operation validates an input, and so documents a 422. */
    private function validates(): bool
    {
        foreach ($this->router->routes() as $route) {
            if ($route->input !== null && !OpenApiDocs::serves($route)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed> */
    private function operation(Route $route): array
    {
        $responses = ['200' => ['description' => 'Successful response']];
        // Only an input is validated: an operation without one never answers 422.
        if ($route->input !== null) {
            $responses['422'] = [
                'description' => 'Validation failed',
                'content' => ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/' . self::VALIDATION_PROBLEM]]],
            ];
        }
        $responses['500'] = [
            'description' => 'Internal server error',
            'content' => ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/' . self::PROBLEM]]],
        ];
        $operation = [
            'operationId' => $route->name ?? strtolower($route->method) . str_replace(['/', '{', '}'], ['.', '', ''], $route->path),
            'responses' => $responses,
        ];
        if ($route->summary !== null) {
            $operation['summary'] = $route->summary;
        }
        if ($route->tags !== []) {
            $operation['tags'] = $route->tags;
        }
        if ($route->parameterNames !== []) {
            $operation['parameters'] = array_map(
                static fn (string $name): array => [
                    'name' => $name,
                    'in' => 'path',
                    'required' => true,
                    'schema' => self::pathSchema($route, $name),
                ],
                $route->parameterNames,
            );
        }
        if ($route->input !== null && is_a($route->input, Input::class, true) && in_array($route->method, ['GET', 'HEAD', 'DELETE'], true)) {
            $schema = $route->input::schema();
            $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            foreach ($properties as $name => $property) {
                $operation['parameters'][] = [
                    'name' => $name,
                    'in' => 'query',
                    'required' => in_array($name, $required, true),
                    'schema' => $property,
                ];
            }
        } elseif ($route->input !== null) {
            $operation['requestBody'] = [
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/' . self::shortName($route->input)],
                    ],
                ],
                'x-pam-class' => $route->input,
            ];
        }
        if ($route->output !== null) {
            $reference = ['$ref' => '#/components/schemas/' . self::shortName($route->output)];
            // A JsonResource answers {"data": ...} (JsonResource::toResponse()).
            $responses['200']['content'] = [
                'application/json' => ['schema' => is_a($route->output, JsonResource::class, true)
                    ? ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => $reference]]
                    : $reference],
            ];
            $responses['200']['x-pam-class'] = $route->output;
            $operation['responses'] = $responses;
        }
        return $operation;
    }

    /**
     * The schema of a path parameter: what its RouteConstraint accepts, or any string.
     * `Router::constrain()` writes the constraint's pattern into the route's regular
     * expression, which is where it is read back.
     *
     * @return array<string, mixed>
     */
    private static function pathSchema(Route $route, string $name): array
    {
        foreach (RouteConstraint::cases() as $constraint) {
            if (!str_contains($route->pattern, '(?P<' . $name . '>' . $constraint->pattern() . ')')) {
                continue;
            }
            return match ($constraint) {
                RouteConstraint::Integer => ['type' => 'integer', 'minimum' => 0],
                RouteConstraint::Uuid => ['type' => 'string', 'format' => 'uuid', 'pattern' => '^' . $constraint->pattern() . '$'],
                default => ['type' => 'string', 'pattern' => '^' . $constraint->pattern() . '$'],
            };
        }
        return ['type' => 'string'];
    }

    /**
     * An Input's schema comes from its properties. Any other class (a JsonResource, whose
     * toArray() is code) is an object unless it declares `public static function
     * openApiSchema(): array`, which is then used as is.
     *
     * @param class-string $class
     * @return array<string, mixed>
     */
    private static function classSchema(string $class): array
    {
        if (is_a($class, Input::class, true)) {
            return $class::schema();
        }
        if (method_exists($class, 'openApiSchema')) {
            $method = new \ReflectionMethod($class, 'openApiSchema');
            if ($method->isStatic() && $method->isPublic() && $method->getNumberOfRequiredParameters() === 0) {
                $schema = $method->invoke(null);
                if (is_array($schema)) {
                    /** @var array<string, mixed> $schema */
                    return [...$schema, 'x-pam-class' => $class];
                }
            }
        }
        return ['type' => 'object', 'x-pam-class' => $class];
    }

    /**
     * RFC 9457 problem details as `Nimbus\Http\ProblemDetailsRenderer` writes them.
     *
     * @return array<string, mixed>
     */
    private static function problemSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['type', 'title', 'status', 'code'],
            'properties' => [
                'type' => ['type' => 'string', 'format' => 'uri'],
                'title' => ['type' => 'string'],
                'status' => ['type' => 'integer', 'minimum' => 100, 'maximum' => 599],
                'code' => ['type' => 'integer', 'description' => 'Nimbus problem code (Nimbus\\Http\\ProblemCode)'],
            ],
        ];
    }

    private static function method(string $class, mixed $method): ?\ReflectionMethod
    {
        return is_string($method) ? new \ReflectionMethod($class, $method) : null;
    }

    /**
     * The Input a handler receives, if any; read once when the document is generated.
     *
     * @return ?class-string<Input>
     */
    private static function inputParameter(Route $route): ?string
    {
        $handler = $route->sourceHandler;
        try {
            $function = match (true) {
                is_array($handler) && is_string($handler[0]) => self::method($handler[0], $handler[1]),
                is_string($handler) && method_exists($handler, '__invoke') => new \ReflectionMethod($handler, '__invoke'),
                $handler instanceof \Closure => new \ReflectionFunction($handler),
                default => null,
            };
        } catch (\ReflectionException) {
            return null;
        }
        foreach ($function?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType) {
                $class = $type->getName();
                if (is_a($class, Input::class, true)) {
                    return $class;
                }
            }
        }
        return null;
    }

    /** @param class-string $class */
    private static function shortName(string $class): string
    {
        return (new \ReflectionClass($class))->getShortName();
    }
}
