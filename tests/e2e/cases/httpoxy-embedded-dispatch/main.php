<?php

declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Internal\Runtime;

// Without the extension's $_SERVER (an embedder's call, JSON headers), the
// runtime builds $_SERVER in PHP: a "Proxy:" header must stay out of it there
// too (httpoxy, CVE-2016-5385), whatever the case of its name.
$seen = [];
Runtime::registerHttpHandler(static function (Request $request, Response $response) use (&$seen): Response {
    $seen = [
        'serverHasProxy' => array_key_exists('HTTP_PROXY', $_SERVER),
        'header' => $request->getHeader('proxy'),
        'forwardedFor' => $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null,
    ];

    return $response->send('ok');
});

foreach (['Proxy', 'PROXY', 'proxy'] as $index => $name) {
    $seen = [];
    $headers = json_encode([$name => ['http://127.0.0.1:1'], 'X-Forwarded-For' => ['203.0.113.9']], JSON_THROW_ON_ERROR);
    Runtime::beginHttpDispatch('GET', '/', $headers, '', '{}', 'httpoxy-' . $index);
    echo $name, ': ', json_encode($seen, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
}
