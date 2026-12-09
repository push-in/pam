<?php

declare(strict_types=1);

namespace Nimbus\Tests\OpenApi;

use Nimbus\App;
use Nimbus\OpenApi\OpenApiDocs;
use Nimbus\OpenApi\OpenApiGenerator;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(OpenApiDocs::class)]
#[CoversClass(OpenApiGenerator::class)]
final class OpenApiDocsTest extends TestCase
{
    public function testThePageLoadsOneExactScalarBuildCheckedByItsIntegrity(): void
    {
        $page = self::page(self::app());

        self::assertMatchesRegularExpression('#^https://cdn\.jsdelivr\.net/npm/@scalar/api-reference@\d+\.\d+\.\d+/dist/browser/standalone\.js$#', OpenApiDocs::SCALAR_URL);
        self::assertStringContainsString('@' . OpenApiDocs::SCALAR_VERSION . '/', OpenApiDocs::SCALAR_URL);
        self::assertMatchesRegularExpression('#^sha384-[A-Za-z0-9+/]{64}$#', OpenApiDocs::SCALAR_INTEGRITY);
        self::assertStringContainsString(
            '<script src="' . OpenApiDocs::SCALAR_URL . '" integrity="' . OpenApiDocs::SCALAR_INTEGRITY . '" crossorigin="anonymous"></script>',
            $page['body'],
        );
        self::assertSame(1, substr_count($page['body'], '@scalar/api-reference'), 'no other, unpinned copy');
        // Settings travel in a data block, so the page needs no inline script.
        self::assertStringContainsString('<script id="api-reference" type="application/json" data-url="/docs/openapi.json"', $page['body']);
    }

    public function testThePolicyAllowsThatScriptAndNothingInline(): void
    {
        $page = self::page(self::app());

        self::assertSame(
            "default-src 'none'; script-src " . OpenApiDocs::SCALAR_URL . "; style-src 'unsafe-inline'; img-src 'self' data:; "
            . "font-src 'self' data:; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            $page['headers']['content-security-policy'][0] ?? null,
        );
        self::assertSame(['nosniff'], $page['headers']['x-content-type-options'] ?? null);
        self::assertSame(['no-referrer'], $page['headers']['referrer-policy'] ?? null);
    }

    public function testTheDocumentationIsNotPartOfTheApiItDescribes(): void
    {
        $app = self::app();
        OpenApiDocs::register($app, '/reference/');

        $paths = array_keys(OpenApiGenerator::forApp($app)->generate()['paths']);
        $served = json_decode((string) $app->handle(new Request('GET', '/docs/openapi.json', [], [], ''), new Response())->export()['body'], true, 64, JSON_THROW_ON_ERROR);

        self::assertSame(['/orders'], $paths);
        self::assertIsArray($served);
        self::assertIsArray($served['paths'] ?? null);
        self::assertSame(['/orders'], array_keys($served['paths']));
        self::assertSame(200, $app->handle(new Request('GET', '/reference', [], [], ''), new Response())->export()['status']);
    }

    public function testAScriptFromThisOriginIsAllowedAsSelf(): void
    {
        $app = new App(discoverPackages: false);
        OpenApiDocs::register($app, assetUrl: '/assets/scalar/standalone.js');
        $page = self::page($app);

        self::assertStringContainsString('<script src="/assets/scalar/standalone.js"></script>', $page['body']);
        self::assertStringContainsString("script-src 'self';", $page['headers']['content-security-policy'][0] ?? '');
        self::assertStringNotContainsString('cdn.jsdelivr.net', $page['body']);
    }

    public function testAnotherHttpsHostIsAllowedForThatFileWithItsIntegrity(): void
    {
        $app = new App(discoverPackages: false);
        $integrity = 'sha384-' . base64_encode(hash('sha384', 'scalar', true));
        OpenApiDocs::register($app, assetUrl: 'https://static.example.com/scalar/1.87.1/standalone.js', assetIntegrity: $integrity);
        $page = self::page($app);

        self::assertStringContainsString(
            '<script src="https://static.example.com/scalar/1.87.1/standalone.js" integrity="' . $integrity . '" crossorigin="anonymous"></script>',
            $page['body'],
        );
        self::assertStringContainsString('script-src https://static.example.com/scalar/1.87.1/standalone.js;', $page['headers']['content-security-policy'][0] ?? '');
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function refusedAssets(): iterable
    {
        $integrity = 'sha384-' . base64_encode(hash('sha384', 'scalar', true));
        yield 'https without integrity' => ['https://static.example.com/scalar.js', null];
        yield 'cleartext' => ['http://static.example.com/scalar.js', $integrity];
        yield 'script URL' => ['javascript:alert(1)', $integrity];
        yield 'protocol-relative' => ['//static.example.com/scalar.js', $integrity];
        yield 'query, which a policy cannot name' => ['https://static.example.com/scalar.js?v=1', $integrity];
        yield 'credentials' => ['https://user:secret@static.example.com/scalar.js', $integrity];
        yield 'relative path' => ['assets/scalar.js', null];
        yield 'quote that ends the attribute' => ['/assets/scalar.js" onload="alert(1)', null];
        yield 'separator that adds a directive' => ['https://static.example.com/a.js;script-src *', $integrity];
        yield 'integrity that is not a hash' => ['/assets/scalar.js', 'sha1-abc'];
    }

    #[DataProvider('refusedAssets')]
    public function testUnsafeOrUnnameableAssetsAreRefused(string $url, ?string $integrity): void
    {
        $this->expectException(\InvalidArgumentException::class);

        OpenApiDocs::register(new App(discoverPackages: false), assetUrl: $url, assetIntegrity: $integrity);
    }

    public function testAnIntegrityWithoutItsAssetIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        OpenApiDocs::register(new App(discoverPackages: false), assetIntegrity: OpenApiDocs::SCALAR_INTEGRITY);
    }

    private static function app(): App
    {
        $app = new App(discoverPackages: false);
        $app->get('/orders', static fn (Response $response): Response => $response->json([]));
        OpenApiDocs::register($app);

        return $app;
    }

    /** @return array{status: int, headers: array<string, list<string>>, body: string} */
    private static function page(App $app): array
    {
        $page = $app->handle(new Request('GET', '/docs', [], [], ''), new Response())->export();
        self::assertSame(200, $page['status']);
        self::assertIsString($page['body']);

        return ['status' => $page['status'], 'headers' => $page['headers'], 'body' => $page['body']];
    }
}
