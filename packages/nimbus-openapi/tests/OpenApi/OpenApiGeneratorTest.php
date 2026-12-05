<?php

declare(strict_types=1);

namespace Nimbus\Tests\OpenApi;

use Nimbus\App;
use Nimbus\Http\JsonResource;
use Nimbus\OpenApi\ClientLanguage;
use Nimbus\OpenApi\CompatibilityChangeCode;
use Nimbus\OpenApi\CompatibilityChecker;
use Nimbus\OpenApi\OpenApiDocs;
use Nimbus\OpenApi\OpenApiGenerator;
use Nimbus\Validation\Attributes\Email;
use Nimbus\Validation\Attributes\Field;
use Nimbus\Validation\Attributes\In;
use Nimbus\Validation\Attributes\Max;
use Nimbus\Validation\Attributes\Min;
use Nimbus\Validation\FormRequest;
use Nimbus\Validation\Input;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OpenApiGenerator::class)]
#[CoversClass(OpenApiDocs::class)]
#[CoversClass(CompatibilityChecker::class)]
final class OpenApiGeneratorTest extends TestCase
{
    public function testOpenApiUsesFluentRouteMetadata(): void
    {
        $app = new App(discoverPackages: false);
        $app->post('/users/{user}', static fn (Response $response): Response => $response->json([]))
            ->name('users.update')
            ->summary('Update a user')
            ->tags(['Users'])
            ->input(UpdateUserRequest::class)
            ->output(UserResource::class);

        $document = OpenApiGenerator::forApp($app, 'Example', '2.0.0')->generate();

        self::assertSame('3.1.0', $document['openapi']);
        self::assertSame('users.update', self::at($document, 'paths', '/users/{user}', 'post', 'operationId'));
        self::assertSame(['Users'], self::at($document, 'paths', '/users/{user}', 'post', 'tags'));
        self::assertSame(UpdateUserRequest::class, self::at($document, 'components', 'schemas', 'UpdateUserRequest', 'x-pam-class'));
        self::assertSame('2.0.0', self::at($document, 'info', 'version'));
    }

    public function testGeneratesThreeTypedClientSurfaces(): void
    {
        $app = new App(discoverPackages: false);
        $app->get('/users', static fn (Request $request, Response $response): Response => $response->json([]))
            ->name('users.index');
        $openApi = OpenApiGenerator::forApp($app);

        self::assertStringContainsString('users_index', $openApi->client(ClientLanguage::TypeScript));
        self::assertStringContainsString('users_index', $openApi->client(ClientLanguage::Kotlin));
        self::assertStringContainsString('users_index', $openApi->client(ClientLanguage::Swift));

        $app->get('/users/{id}', static fn (Request $request, Response $response): Response => $response->json([]))
            ->name('users.show');
        self::assertStringContainsString(
            'encodeURIComponent(String(id))',
            OpenApiGenerator::forApp($app)->client(ClientLanguage::TypeScript),
        );
    }

    public function testDocsDescribeInputsFromTheHandlerSignature(): void
    {
        $app = new App(discoverPackages: false);
        $app->post('/products', static fn (DocumentedProduct $input, Response $response): Response => $response->json([]));
        $app->get('/search', static fn (DocumentedSearch $input, Response $response): Response => $response->json([]));
        OpenApiDocs::register($app);

        $document = json_decode((string) $app->handle(new Request('GET', '/docs/openapi.json', [], [], ''), new Response())->export()['body'], true, 64, JSON_THROW_ON_ERROR);
        $schema = self::at($document, 'components', 'schemas', 'DocumentedProduct');
        self::assertSame(['name', 'price_in_cents'], self::at($schema, 'required'));
        self::assertSame(['type' => 'string', 'maxLength' => 120], self::at($schema, 'properties', 'name'));
        self::assertSame(['type' => 'integer', 'minimum' => 1], self::at($schema, 'properties', 'price_in_cents'));
        self::assertSame(['type' => 'integer', 'enum' => [1, 2]], self::at($schema, 'properties', 'status'));
        self::assertSame(['type' => ['string', 'null']], self::at($schema, 'properties', 'description'));
        self::assertSame('email', self::at($schema, 'properties', 'contact', 'properties', 'email', 'format'));
        self::assertSame('#/components/schemas/DocumentedProduct', self::at($document, 'paths', '/products', 'post', 'requestBody', 'content', 'application/json', 'schema', '$ref'));
        $query = self::at($document, 'paths', '/search', 'get', 'parameters');
        self::assertIsArray($query);
        self::assertSame(['q', 'sort'], array_column($query, 'name'));
        self::assertSame(['type' => 'string', 'enum' => ['recent', 'price']], self::at($query, 1, 'schema'));

        $page = $app->handle(new Request('GET', '/docs', [], [], ''), new Response())->export();
        self::assertStringContainsString('data-url="/docs/openapi.json"', $page['body']);
    }

    public function testCompatibilityCheckerReportsRemovedOperations(): void
    {
        $before = new App(discoverPackages: false);
        $before->get('/users', static fn (Response $response): Response => $response->json([]));
        $before->get('/orders', static fn (Response $response): Response => $response->json([]));
        $after = new App(discoverPackages: false);
        $after->get('/users', static fn (Response $response): Response => $response->json([]));

        $changes = (new CompatibilityChecker())->breakingChanges(
            OpenApiGenerator::forApp($before)->generate(),
            OpenApiGenerator::forApp($after)->generate(),
        );

        self::assertCount(1, $changes);
        self::assertSame(CompatibilityChangeCode::PathRemoved, $changes[0]->code);
    }

    private static function at(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }
        return $value;
    }
}

enum DocumentedStatus: int
{
    case Active = 1;
    case Archived = 2;
}

final class DocumentedContact extends Input
{
    #[Email]
    public string $email;
}

final class DocumentedProduct extends Input
{
    #[Max(120)]
    public string $name;

    #[Field('price_in_cents'), Min(1)]
    public int $price;

    public DocumentedStatus $status = DocumentedStatus::Active;

    public ?string $description;

    public ?DocumentedContact $contact = null;

    /** @var list<string> */
    #[Max(10)]
    public array $tags = [];
}

final class DocumentedSearch extends Input
{
    #[Min(2)]
    public string $q;

    #[In('recent', 'price')]
    public string $sort = 'recent';
}

final class UpdateUserRequest extends FormRequest
{
    public function rules(): array
    {
        return ['name' => ['required', 'string']];
    }
}

final readonly class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => 1];
    }
}
