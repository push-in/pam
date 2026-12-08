<?php

declare(strict_types=1);

use Nimbus\App;
use Nimbus\Testing\TestClient;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\TestCase;
use Product\Contracts\ProductMutation;
use Product\Contracts\ProductMutationReceipt;
use Product\Contracts\ProductSnapshot;
use Product\Contracts\ProductSurface;

final class ApplicationTest extends TestCase
{
    public function test_shared_product_status_contract(): void
    {
        $app = new App(discoverPackages: false);
        $app->get('/api/status', static fn (Request $request, Response $response): Response => $response
            ->header('cache-control', 'no-store')
            ->json(ProductSnapshot::operational(ProductSurface::Server)->toArray()));

        (new TestClient($app))
            ->get('/api/status')
            ->assertSuccessful()
            ->assertHeader('cache-control', 'no-store')
            ->assertJson(['versionCode' => 1, 'surfaceCode' => 1, 'stateCode' => 1, 'headline' => 'All systems ready']);
        self::addToAssertionCount(1);
    }

    public function test_check_in_mutation_is_idempotent_and_versioned(): void
    {
        $app = new App(discoverPackages: false);
        $app->post('/api/check-ins', static function (Request $request, Response $response): Response {
            try {
                $payload = $request->json();
                if (! is_array($payload)) {
                    throw new UnexpectedValueException;
                }
                $mutation = ProductMutation::fromArray($payload);
                $key = $request->getHeader('idempotency-key');
                if (! is_string($key) || ! hash_equals($mutation->idempotencyKey, $key)) {
                    throw new UnexpectedValueException;
                }

                return $response->json(ProductMutationReceipt::accepted($mutation)->toArray(), 202);
            } catch (Throwable) {
                return $response->json(['message' => 'Invalid product mutation.'], 422);
            }
        });

        $payload = ProductMutation::checkIn('check-in:test-device:1')->toArray();
        $headers = ['idempotency-key' => 'check-in:test-device:1'];
        $expected = [
            'versionCode' => 1,
            'mutationKindCode' => 1,
            'mutationStateCode' => 1,
            'idempotencyKey' => 'check-in:test-device:1',
        ];
        (new TestClient($app))->postJson('/api/check-ins', $payload, $headers)->assertStatus(202)->assertJson($expected);
        (new TestClient($app))->postJson('/api/check-ins', $payload, $headers)->assertStatus(202)->assertJson($expected);
        (new TestClient($app))->postJson('/api/check-ins', $payload, ['idempotency-key' => 'wrong'])->assertStatus(422);
        self::addToAssertionCount(3);
    }
}
