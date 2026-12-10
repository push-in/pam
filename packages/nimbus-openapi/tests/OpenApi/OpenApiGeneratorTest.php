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
#[CoversClass(\Nimbus\OpenApi\ClientGenerator::class)]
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

    public function testGeneratesThreeClientStubs(): void
    {
        $app = new App(discoverPackages: false);
        $app->get('/users', static fn (Request $request, Response $response): Response => $response->json([]))
            ->name('users.index');
        $openApi = OpenApiGenerator::forApp($app);

        self::assertStringContainsString('users_index', $openApi->client(ClientLanguage::TypeScript));
        self::assertStringContainsString('users_index', $openApi->client(ClientLanguage::Kotlin));
        self::assertStringContainsString('users_index', $openApi->client(ClientLanguage::Swift));
    }

    /**
     * A path parameter is one segment in every language: `/` is `%2F` and a space `%20`
     * (`1/../../admin` cannot reach another path), and `.` or `..` is refused (#536).
     */
    public function testPathParametersStayOneSegment(): void
    {
        $clients = self::orderClients();

        self::assertStringContainsString("`/api/orders/\${pathSegment(id)}`", $clients['typescript']);
        self::assertStringContainsString('encodeURIComponent(text)', $clients['typescript']);
        self::assertStringContainsString("if (text === '' || text === '.' || text === '..')", $clients['typescript']);

        self::assertStringContainsString('"/api/orders/${segment(id)}"', $clients['kotlin']);
        self::assertStringNotContainsString('URLEncoder', $clients['kotlin'], 'Form encoding turns a space into +.');
        self::assertStringContainsString('c in 0x30..0x39 || c in 0x41..0x5a || c in 0x61..0x7a || c == 0x2d || c == 0x2e || c == 0x5f || c == 0x7e', $clients['kotlin']);
        self::assertStringContainsString('require(value != "" && value != "." && value != "..")', $clients['kotlin']);
        self::assertStringContainsString('.onMalformedInput(java.nio.charset.CodingErrorAction.REPORT)', $clients['kotlin'], 'A lone surrogate must not become "?".');

        self::assertStringContainsString('"/api/orders/" + segment(id)', $clients['swift']);
        self::assertStringNotContainsString('urlPathAllowed', $clients['swift'], 'It lets "/" through.');
        self::assertStringContainsString('CharacterSet(charactersIn: "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~")', $clients['swift']);
        self::assertStringContainsString('guard !value.isEmpty, value != ".", value != ".."', $clients['swift']);
    }

    /** An operation with a request body takes `body`; one without does not (#536). */
    public function testOperationsWithARequestBodyTakeIt(): void
    {
        $clients = self::orderClients();

        self::assertStringContainsString("orders_store = (body: unknown) => this.request('POST', `/api/orders`, body);", $clients['typescript']);
        self::assertStringContainsString("orders_show = (id: string | number) => this.request('GET', `/api/orders/\${pathSegment(id)}`);", $clients['typescript']);
        self::assertStringContainsString('export type PamApiRequest = (method: string, path: string, body?: unknown) => Promise<unknown>;', $clients['typescript']);

        self::assertStringContainsString('suspend fun orders_store(body: Any?) = request("POST", "/api/orders", body)', $clients['kotlin']);
        self::assertStringContainsString('suspend fun orders_show(id: String) = request("GET", "/api/orders/${segment(id)}", null)', $clients['kotlin']);

        self::assertStringContainsString('func orders_store(body: (any Encodable)?) async throws -> Any { try await request("POST", "/api/orders", body) }', $clients['swift']);
        self::assertStringContainsString('func orders_show(id: String) async throws -> Any { try await request("GET", "/api/orders/" + segment(id), nil) }', $clients['swift']);
    }

    /**
     * Only the methods of a path item become operations, so a document's keys never reach the
     * generated source as code; the literal parts of a path are escaped for each language.
     */
    public function testOnlyHttpMethodsBecomeOperationsAndLiteralPathsAreEscaped(): void
    {
        $generator = new \Nimbus\OpenApi\ClientGenerator(['paths' => [
            '/x' => [
                'get' => ['operationId' => 'x.show'],
                "get', `x`); globalThis.PWNED = 1; ('" => ['operationId' => 'evil'],
                'parameters' => ['operationId' => 'not.an.operation'],
                'summary' => ['operationId' => 'neither'],
            ],
            '/q"${-}`\\(b)$c/{id}' => ['post' => ['operationId' => 'literal', 'requestBody' => ['content' => []]]],
        ]]);
        $typescript = $generator->generate(ClientLanguage::TypeScript);
        $kotlin = $generator->generate(ClientLanguage::Kotlin);
        $swift = $generator->generate(ClientLanguage::Swift);
        foreach ([$typescript, $kotlin, $swift] as $client) {
            self::assertStringContainsString('x_show', $client);
            self::assertStringNotContainsString('PWNED', $client);
            self::assertStringNotContainsString('evil', $client);
            self::assertStringNotContainsString('not_an_operation', $client);
            self::assertStringNotContainsString('neither', $client);
        }
        self::assertStringContainsString('`/q"\\${-}\\`\\\\(b)$c/${pathSegment(id)}`', $typescript);
        self::assertStringContainsString('"/q\\"\\${-}`\\\\(b)\\$c/${segment(id)}"', $kotlin);
        self::assertStringContainsString('"/q\\"${-}`\\\\(b)$c/" + segment(id)', $swift);
    }

    /** The TypeScript stub, run by Node (type stripping): what reaches `request`. */
    public function testTheTypeScriptStubEncodesWhatItSends(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '' || trim((string) shell_exec(escapeshellarg($node) . ' --experimental-strip-types -e "const x: number = 1; process.stdout.write(String(x))" 2>/dev/null')) !== '1') {
            self::markTestSkipped('Node with TypeScript type stripping is not available.');
        }
        $directory = sys_get_temp_dir() . '/nimbus-openapi-client-' . bin2hex(random_bytes(4));
        mkdir($directory);
        try {
            file_put_contents($directory . '/client.ts', self::orderClients()['typescript']);
            file_put_contents($directory . '/run.ts', <<<'TS'
                import { PamApiClient } from './client.ts';
                const seen: string[] = [];
                const client = new PamApiClient(async (method, path, body) => { seen.push(`${method} ${path} ${JSON.stringify(body ?? null)}`); return null; });
                await client.orders_show('1/../../admin');
                await client.orders_show('a b?c#d%e');
                await client.orders_show(42);
                await client.orders_store({ customer: 'Ada' });
                for (const id of ['', '.', '..']) {
                    try { await client.orders_show(id); seen.push(`accepted ${id}`); } catch { seen.push(`refused ${id}`); }
                }
                process.stdout.write(seen.join('\n'));
                TS);
            $output = (string) shell_exec('cd ' . escapeshellarg($directory) . ' && ' . escapeshellarg($node) . ' --experimental-strip-types --no-warnings run.ts 2>&1');
        } finally {
            array_map(unlink(...), glob($directory . '/*') ?: []);
            rmdir($directory);
        }
        self::assertSame(implode("\n", [
            'GET /api/orders/1%2F..%2F..%2Fadmin null',
            'GET /api/orders/a%20b%3Fc%23d%25e null',
            'GET /api/orders/42 null',
            'POST /api/orders {"customer":"Ada"}',
            'refused ',
            'refused .',
            'refused ..',
        ]), $output);
    }

    /** @return array{typescript: string, kotlin: string, swift: string} */
    private static function orderClients(): array
    {
        $app = new App(discoverPackages: false);
        $app->post('/api/orders', static fn (Response $response): Response => $response->json([]))
            ->name('orders.store')->input(UpdateUserRequest::class);
        $app->get('/api/orders/{id}', static fn (Response $response): Response => $response->json([]))
            ->name('orders.show');
        $openApi = OpenApiGenerator::forApp($app);
        return [
            'typescript' => $openApi->client(ClientLanguage::TypeScript),
            'kotlin' => $openApi->client(ClientLanguage::Kotlin),
            'swift' => $openApi->client(ClientLanguage::Swift),
        ];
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
