<?php

declare(strict_types=1);

namespace PamBench\Slim;

use PamBench\Bench;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\App;

/** The benchmark routes; every entry (pam.php, public/index.php, worker.php) registers these. */
function routes(App $app): App
{
    $json = static function (Response $response, mixed $data): Response {
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json');
    };

    $app->get('/plaintext', static function (Request $request, Response $response): Response {
        $response->getBody()->write(Bench::PLAINTEXT);
        return $response->withHeader('Content-Type', 'text/plain');
    });
    $app->get('/json', static fn (Request $request, Response $response): Response => $json($response, ['message' => Bench::PLAINTEXT]));
    $app->get('/db', static fn (Request $request, Response $response): Response => $json($response, Bench::randomWorld()));
    $app->get('/queries', static fn (Request $request, Response $response): Response => $json(
        $response,
        Bench::worlds($request->getQueryParams()['n'] ?? 1),
    ));
    $app->get('/fortunes', static function (Request $request, Response $response): Response {
        $response->getBody()->write(Bench::fortunesHtml(Bench::fortunes()));
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    });
    $app->post('/upload', static fn (Request $request, Response $response): Response => $json(
        $response,
        ['sha256' => hash('sha256', (string) $request->getBody())],
    ));
    $app->get('/session', static function (Request $request, Response $response) use ($json): Response {
        $visit = Bench::visit($request->getCookieParams()[Bench::SESSION_COOKIE] ?? null);
        $response = $json($response, ['visits' => $visit['visits']]);
        return $visit['new']
            ? $response->withHeader('Set-Cookie', Bench::SESSION_COOKIE . '=' . $visit['id'] . '; Path=/; HttpOnly')
            : $response;
    });
    $app->get('/_runtime', static fn (Request $request, Response $response): Response => $json($response, Bench::runtime()));
    $app->addRoutingMiddleware();
    $app->addErrorMiddleware(false, true, false);
    return $app;
}
