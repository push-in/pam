<?php

declare(strict_types=1);

namespace App;

use PamBench\Bench;
use Pam\Http\Request;
use Pam\Http\Response;

final readonly class BenchController
{
    public function plaintext(Request $request, Response $response): Response
    {
        return $response->header('Content-Type', 'text/plain')->send(Bench::PLAINTEXT);
    }

    public function json(Request $request, Response $response): Response
    {
        return $response->json(['message' => Bench::PLAINTEXT]);
    }

    public function db(Request $request, Response $response): Response
    {
        return $response->json(Bench::randomWorld());
    }

    public function queries(Request $request, Response $response): Response
    {
        return $response->json(Bench::worlds($request->getQuery('n', 1)));
    }

    public function fortunes(Request $request, Response $response): Response
    {
        return $response->header('Content-Type', 'text/html; charset=utf-8')->send(Bench::fortunesHtml(Bench::fortunes()));
    }

    public function session(Request $request, Response $response): Response
    {
        $visit = Bench::visit(Bench::cookie($request->getHeader('cookie') ?? '', Bench::SESSION_COOKIE));
        if ($visit['new']) {
            $response->header('Set-Cookie', Bench::SESSION_COOKIE . '=' . $visit['id'] . '; Path=/; HttpOnly');
        }
        return $response->json(['visits' => $visit['visits']]);
    }

    public function upload(Request $request, Response $response): Response
    {
        return $response->json(['sha256' => hash('sha256', $request->body())]);
    }

    public function runtime(Request $request, Response $response): Response
    {
        return $response->json(Bench::runtime());
    }
}
