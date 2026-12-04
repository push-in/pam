<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Item;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final class BenchController
{
    private const PRODUCTS = [
        ['id' => 1, 'name' => 'Keyboard', 'price' => 49.9],
        ['id' => 2, 'name' => 'Mouse', 'price' => 19.9],
        ['id' => 3, 'name' => 'Monitor', 'price' => 199.0],
        ['id' => 4, 'name' => 'Headset', 'price' => 79.5],
        ['id' => 5, 'name' => 'Webcam', 'price' => 59.0],
    ];

    public function text(): Response
    {
        return response('Hello, World!', 200, ['Content-Type' => 'text/plain']);
    }

    public function json(): JsonResponse
    {
        return response()->json(self::PRODUCTS);
    }

    public function db(): JsonResponse
    {
        return response()->json(Item::findOrFail(random_int(1, 1000)));
    }
}
