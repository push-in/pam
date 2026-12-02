<?php

declare(strict_types=1);

namespace App\Controllers;

use Pam\Http\Request;
use Pam\Http\Response;

final readonly class PingController
{
    public function show(Request $request, Response $response): Response
    {
        return $response->json(['message' => 'pong']);
    }
}
