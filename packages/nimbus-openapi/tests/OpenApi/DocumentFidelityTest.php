<?php

declare(strict_types=1);

namespace Nimbus\Tests\OpenApi;

use Nimbus\App;
use Nimbus\Http\JsonResource;
use Nimbus\OpenApi\OpenApiGenerator;
use Nimbus\RouteConstraint;
use Nimbus\Validation\Attributes\Min;
use Nimbus\Validation\Input;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The document says what the routes do, so that community generators (openapi-typescript,
 * openapi-generator, swift-openapi-generator) produce usable types (push-in/pam-team#541):
 * the real responses validate against the documented schemas.
 */
#[CoversClass(OpenApiGenerator::class)]
final class DocumentFidelityTest extends TestCase
{
    private const string DOCUMENT_URI = 'https://example.test/openapi.json';

    public function testRouteConstraintsBecomeParameterSchemas(): void
    {
        $app = new App(discoverPackages: false);
        $handler = static fn (Response $response): Response => $response->json([]);
        $app->get('/orders/{id}', $handler)->where('id', RouteConstraint::Integer);
        $app->get('/invoices/{invoice}', $handler)->where('invoice', RouteConstraint::Uuid);
        $app->get('/posts/{slug}/{lang}', $handler)->where('slug', RouteConstraint::Slug);
        $app->get('/codes/{code}', $handler)->where('code', '[A-Z]{3}');

        $document = OpenApiGenerator::forApp($app)->generate();

        self::assertSame(['type' => 'integer', 'minimum' => 0], $this->parameter($document, '/orders/{id}', 'id'));
        self::assertSame(
            ['type' => 'string', 'format' => 'uuid', 'pattern' => '^' . RouteConstraint::Uuid->pattern() . '$'],
            $this->parameter($document, '/invoices/{invoice}', 'invoice'),
        );
        self::assertSame(
            ['type' => 'string', 'pattern' => '^' . RouteConstraint::Slug->pattern() . '$'],
            $this->parameter($document, '/posts/{slug}/{lang}', 'slug'),
        );
        // Unconstrained, and a custom expression, stay strings.
        self::assertSame(['type' => 'string'], $this->parameter($document, '/posts/{slug}/{lang}', 'lang'));
        self::assertSame(['type' => 'string'], $this->parameter($document, '/codes/{code}', 'code'));
    }

    public function testOnlyAnOperationWithAnInputDocumentsA422(): void
    {
        $document = OpenApiGenerator::forApp($this->ordersApp())->generate();

        foreach ([['/api/orders/{id}', 'get'], ['/api/orders/{id}', 'delete']] as [$path, $method]) {
            $responses = $this->at($document, 'paths', $path, $method, 'responses');
            self::assertIsArray($responses);
            self::assertArrayNotHasKey('422', $responses, "{$method} {$path}");
            self::assertSame(
                '#/components/schemas/ProblemDetails',
                $this->at($responses, '500', 'content', 'application/problem+json', 'schema', '$ref'),
            );
        }
        self::assertSame(
            '#/components/schemas/ValidationProblemDetails',
            $this->at($document, 'paths', '/api/orders', 'post', 'responses', '422', 'content', 'application/problem+json', 'schema', '$ref'),
        );
        $validationOnly = new App(discoverPackages: false);
        $validationOnly->get('/ping', static fn (Response $response): Response => $response->json([]));
        $schemas = $this->at(OpenApiGenerator::forApp($validationOnly)->generate(), 'components', 'schemas');
        self::assertIsArray($schemas);
        self::assertSame(['ProblemDetails'], array_keys($schemas));
    }

    public function testRealResponsesValidateAgainstTheDocument(): void
    {
        $app = $this->ordersApp();
        $document = OpenApiGenerator::forApp($app)->generate();
        self::assertSame(
            ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['$ref' => '#/components/schemas/FidelityOrderResource']]],
            $this->at($document, 'paths', '/api/orders/{id}', 'get', 'responses', '200', 'content', 'application/json', 'schema'),
        );
        $validator = new Validator();
        $validator->resolver()?->registerRaw((string) json_encode($document, JSON_THROW_ON_ERROR), self::DOCUMENT_URI);

        $show = $this->send($app, 'GET', '/api/orders/42');
        self::assertSame(200, $show['status']);
        $this->assertValid($validator, $show['body'], '/api/orders/{id}', 'get', '200', 'application/json');

        $invalid = $this->send($app, 'POST', '/api/orders', '{"customer":"Ana","quantity":0}');
        self::assertSame(422, $invalid['status']);
        $this->assertValid($validator, $invalid['body'], '/api/orders', 'post', '422', 'application/problem+json');

        // The schema has teeth: the same body without its envelope, or with a string id
        // (what a generator would type from the resource's openApiSchema()), does not validate.
        $bare = json_decode($show['body'], false, 64, JSON_THROW_ON_ERROR)->data;
        $schema = $this->pointer('/api/orders/{id}', 'get', '200', 'application/json');
        self::assertFalse($validator->validate($bare, $schema)->isValid());
        self::assertFalse($validator->validate((object) ['data' => (object) [...(array) $bare, 'id' => '42']], $schema)->isValid());
        self::assertSame(['type' => 'integer'], $this->at($document, 'components', 'schemas', 'FidelityOrderResource', 'properties', 'id'));
    }

    public function testAResourceWithoutASchemaIsAnObjectInsideTheEnvelope(): void
    {
        $app = new App(discoverPackages: false);
        $app->get('/plain', static fn (Response $response): Response => $response->json([]))
            ->output(FidelityPlainResource::class);

        $document = OpenApiGenerator::forApp($app)->generate();

        self::assertSame(['type' => 'object', 'x-pam-class' => FidelityPlainResource::class], $this->at($document, 'components', 'schemas', 'FidelityPlainResource'));
        self::assertSame(['data'], $this->at($document, 'paths', '/plain', 'get', 'responses', '200', 'content', 'application/json', 'schema', 'required'));
    }

    private function ordersApp(): App
    {
        $app = new App(discoverPackages: false);
        $app->post('/api/orders', static fn (FidelityStoreOrder $order): FidelityOrderResource => new FidelityOrderResource(
            ['id' => 1, 'customer' => $order->customer, 'quantity' => $order->quantity],
            201,
        ))->name('orders.store')->output(FidelityOrderResource::class);
        $app->get('/api/orders/{id}', static fn (Request $request): FidelityOrderResource => new FidelityOrderResource(
            ['id' => (int) $request->route('id'), 'customer' => 'Ana', 'quantity' => 2],
        ))->where('id', RouteConstraint::Integer)->name('orders.show')->output(FidelityOrderResource::class);
        $app->delete('/api/orders/{id}', static fn (Response $response): Response => $response->withStatus(204))
            ->name('orders.destroy');
        return $app;
    }

    /** @return array{status: int, body: string} */
    private function send(App $app, string $method, string $path, string $body = ''): array
    {
        $headers = $body === '' ? [] : ['content-type' => ['application/json']];
        $export = $app->handle(new Request($method, $path, [], $headers, $body), new Response())->export();
        return ['status' => $export['status'], 'body' => $export['body']];
    }

    private function assertValid(Validator $validator, string $body, string $path, string $method, string $status, string $type): void
    {
        $result = $validator->validate(json_decode($body, false, 64, JSON_THROW_ON_ERROR), $this->pointer($path, $method, $status, $type));
        $error = $result->error();
        self::assertTrue($result->isValid(), $error === null ? '' : json_encode((new ErrorFormatter())->format($error), JSON_THROW_ON_ERROR) . "\n" . $body);
    }

    /** The URI of a response schema inside the registered document (a JSON pointer fragment). */
    private function pointer(string $path, string $method, string $status, string $type): string
    {
        $escape = static fn (string $segment): string => rawurlencode(str_replace(['~', '/'], ['~0', '~1'], $segment));
        return self::DOCUMENT_URI . '#/paths/' . $escape($path) . '/' . $method . '/responses/' . $status
            . '/content/' . $escape($type) . '/schema';
    }

    /** @param array<string, mixed> $document */
    private function parameter(array $document, string $path, string $name): mixed
    {
        $parameters = $this->at($document, 'paths', $path, 'get', 'parameters');
        self::assertIsArray($parameters);
        foreach ($parameters as $parameter) {
            if (is_array($parameter) && ($parameter['name'] ?? null) === $name) {
                return $parameter['schema'] ?? null;
            }
        }
        self::fail("No parameter {$name} on {$path}.");
    }

    private function at(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }
        return $value;
    }
}

final class FidelityStoreOrder extends Input
{
    public string $customer;

    #[Min(1)]
    public int $quantity;
}

final readonly class FidelityOrderResource extends JsonResource
{
    /** @return array<string, mixed> */
    public static function openApiSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['id', 'customer', 'quantity'],
            'properties' => [
                'id' => ['type' => 'integer'],
                'customer' => ['type' => 'string'],
                'quantity' => ['type' => 'integer', 'minimum' => 1],
            ],
            'additionalProperties' => false,
        ];
    }

    public function toArray(Request $request): array
    {
        /** @var array{id: int, customer: string, quantity: int} $order */
        $order = $this->resource;
        return ['id' => $order['id'], 'customer' => $order['customer'], 'quantity' => $order['quantity']];
    }
}

final readonly class FidelityPlainResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [];
    }
}
