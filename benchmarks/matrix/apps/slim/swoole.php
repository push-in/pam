<?php

declare(strict_types=1);

// Swoole: Swoole\Http\Server with the matrix's worker count in its default mode
// (SWOOLE_BASE since Swoole 5), each worker building the Slim application once
// and answering through chubbyphp-swoole-request-handler, the PSR-15 bridge
// for Swoole. The port and the worker count come from the matrix (BENCH_PORT,
// BENCH_WORKERS).

require __DIR__ . '/vendor/autoload.php';

use Chubbyphp\SwooleRequestHandler\OnRequest;
use Chubbyphp\SwooleRequestHandler\PsrRequestFactory;
use Chubbyphp\SwooleRequestHandler\SwooleResponseEmitter;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UploadedFileFactory;

$server = new Swoole\Http\Server('127.0.0.1', (int) (getenv('BENCH_PORT') ?: 9501));
$server->set([
    'worker_num' => (int) (getenv('BENCH_WORKERS') ?: 4),
    'log_level' => SWOOLE_LOG_WARNING,
]);

$onRequest = null;
$server->on('workerStart', static function () use (&$onRequest): void {
    $onRequest = new OnRequest(
        new PsrRequestFactory(new ServerRequestFactory(), new StreamFactory(), new UploadedFileFactory()),
        new SwooleResponseEmitter(),
        PamBench\Slim\routes(Slim\Factory\AppFactory::create()),
    );
});
$server->on('request', static function (Swoole\Http\Request $request, Swoole\Http\Response $response) use (&$onRequest): void {
    $onRequest($request, $response);
});
$server->start();
