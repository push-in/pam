<?php

declare(strict_types=1);

namespace Nimbus\Tests\Http;

use Nimbus\App;
use Nimbus\Http\ProblemCode;
use Nimbus\Http\ProblemDetailsRenderer;
use Nimbus\Testing\TestClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Every problem `type` points at its page on pamphp.com. The former type,
 * `/problems/<code>` on a .dev domain the project never registered, never
 * resolved: whoever registers that domain would control the page every
 * Nimbus error links to (push-in/pam-team#66).
 */
#[CoversClass(ProblemCode::class)]
#[CoversClass(ProblemDetailsRenderer::class)]
final class ProblemTypeTest extends TestCase
{
    public function testEveryCodeHasItsOwnPageUnderOneBase(): void
    {
        $slugs = [];
        foreach (ProblemCode::cases() as $code) {
            self::assertMatchesRegularExpression('/^[a-z]+(-[a-z]+)*$/', $code->slug(), $code->name);
            self::assertSame(ProblemCode::TYPE_BASE . $code->slug() . '/', $code->type(), $code->name);
            $slugs[] = $code->slug();
        }
        self::assertSame('https://pamphp.com/problems/', ProblemCode::TYPE_BASE);
        self::assertSame($slugs, array_unique($slugs));
    }

    public function testTheSlugsArePartOfThePublicContract(): void
    {
        // Applications compare `type`, and the pages are published under
        // these names: a slug never changes once released.
        self::assertSame([
            1 => 'validation-failed',
            2 => 'unauthenticated',
            3 => 'forbidden',
            4 => 'not-found',
            5 => 'conflict',
            6 => 'rate-limited',
            7 => 'timeout',
            8 => 'internal-error',
            9 => 'method-not-allowed',
            10 => 'invalid-signature',
            11 => 'payload-too-large',
            12 => 'unsupported-media-type',
            13 => 'csrf-token-mismatch',
            14 => 'service-unavailable',
        ], array_combine(
            array_map(static fn (ProblemCode $code): int => $code->value, ProblemCode::cases()),
            array_map(static fn (ProblemCode $code): string => $code->slug(), ProblemCode::cases()),
        ));
    }

    public function testRoutingErrorsCarryTheirPageAsType(): void
    {
        $app = new App(discoverPackages: false);
        $app->get('/item', static fn (): array => ['ok' => true]);
        $client = new TestClient($app);

        $client->get('/missing')
            ->assertStatus(404)
            ->assertHeader('content-type', 'application/problem+json; charset=utf-8')
            ->assertJsonPath('type', 'https://pamphp.com/problems/not-found/')
            ->assertJsonPath('code', 4);
        $client->postJson('/item', [])
            ->assertStatus(405)
            ->assertJsonPath('type', 'https://pamphp.com/problems/method-not-allowed/')
            ->assertJsonPath('code', 9);
    }
}
