<?php

declare(strict_types=1);

namespace Nimbus\Tests;

use Nimbus\App;
use Nimbus\Testing\TestClient;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\TestCase;

final class TestClientAssertionsTest extends TestCase
{
    public function testInMemoryClientOffersFluentAssertions(): void
    {
        $app = new App(discoverPackages: false);
        $app->post('/login', static fn (Request $request, Response $response): Response =>
            $response->header('x-auth-state', 'created')->json(['data' => ['status' => 1]], 201));

        $result = (new TestClient($app))
            ->postJson('/login', ['email' => 'dev@example.com'])
            ->assertStatus(201)
            ->assertSuccessful()
            ->assertHeader('x-auth-state', 'created')
            ->assertJson(['data' => ['status' => 1]])
            ->assertJsonPath('data.status', 1);

        self::assertSame(201, $result->status());
    }
}
