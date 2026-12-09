<?php

declare(strict_types=1);

use Nimbus\App;
use Pam\Http\Request;
use Pam\Http\Response;
use Product\Contracts\ProductMutation;
use Product\Contracts\ProductMutationReceipt;
use Product\Contracts\ProductSnapshot;
use Product\Contracts\ProductSurface;

require __DIR__.'/vendor/autoload.php';

$app = new App;
$app->get('/api/status', static fn (Request $request, Response $response): Response => $response
    ->header('cache-control', 'no-store')
    ->json(ProductSnapshot::operational(ProductSurface::Server)->toArray()));
$app->post('/api/check-ins', static function (Request $request, Response $response): Response {
    try {
        $payload = $request->json();
        if (!is_array($payload)) {
            throw new \UnexpectedValueException('Mutation payload must be an object.');
        }
        $mutation = ProductMutation::fromArray($payload);
        $header = $request->getHeader('idempotency-key');
        if (!is_string($header) || !hash_equals($mutation->idempotencyKey, $header)) {
            throw new \UnexpectedValueException('Idempotency key does not match.');
        }

        return $response
            ->header('cache-control', 'no-store')
            ->json(ProductMutationReceipt::accepted($mutation)->toArray(), 202);
    } catch (\Throwable) {
        return $response
            ->header('cache-control', 'no-store')
            ->json(['message' => 'Invalid product mutation.'], 422);
    }
});
$app->listen((int) (getenv('PAM_PORT') ?: 3000));
