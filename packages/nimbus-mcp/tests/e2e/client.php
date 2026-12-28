<?php

declare(strict_types=1);

// Drives the e2e server with the SDK's own client over real HTTP. Exit code 0 = all checks passed.

use Mcp\Client\Client;
use Mcp\Client\Transport\HttpTransport;
use Mcp\Schema\Content\TextContent;
use Pam\Http\Psr7\Factory;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$base = 'http://127.0.0.1:' . (getenv('PAM_PORT') ?: '39481');

/** Minimal curl PSR-18 client, so the e2e needs no HTTP client package. */
$http = new class () implements ClientInterface {
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[] = $name . ': ' . implode(', ', $values);
        }
        $responseHeaders = [];
        $curl = curl_init((string) $request->getUri());
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $request->getMethod(),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => (string) $request->getBody(),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))][] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        $body = (string) curl_exec($curl);
        $factory = new Factory();
        $response = $factory->createResponse((int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE))->withBody($factory->createStream($body));
        foreach ($responseHeaders as $name => $values) {
            $response = $response->withHeader($name, $values);
        }
        return $response;
    }
};

$failures = 0;
$check = static function (bool $ok, string $what) use (&$failures): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    $failures += $ok ? 0 : 1;
};
$connect = static function (string $user) use ($base, $http): Client {
    $client = Client::builder()->setClientInfo('e2e', '1.0.0')->build();
    $factory = new Factory();
    $client->connect(new HttpTransport($base . '/mcp', ['Authorization' => "Bearer token-{$user}"], $http, $factory, $factory));
    return $client;
};
$text = static function (mixed $result): ?string {
    $content = $result->content[0] ?? null;
    return $content instanceof TextContent ? $content->text : null;
};

$raw = $http->sendRequest((new Factory())->createRequest('POST', $base . '/mcp')->withHeader('Content-Type', 'application/json'));
$check($raw->getStatusCode() === 401, 'no token: 401 (' . $raw->getStatusCode() . ')');

$alice = $connect('alice');
$bob = $connect('bob');
$names = array_map(static fn ($tool): string => $tool->name, $alice->listTools()->tools);
sort($names);
$check($names === ['confirm_between_waits', 'count_calls', 'product_price', 'request_id', 'wait_then_whoami', 'whoami'], 'tools/list: ' . implode(', ', $names));
$check($text($alice->callTool('product_price', ['sku' => 'sku-1'])) === '1990', 'tools/call product_price = 1990');
$resource = $bob->readResource('catalog://currency')->contents[0] ?? null;
$check(isset($resource->text) && json_decode($resource->text, true) === ['currency' => 'BRL'], 'resources/read catalog://currency');
for ($round = 0; $round < 5; ++$round) {
    $check($text($alice->callTool('whoami')) === 'alice' && $text($bob->callTool('whoami')) === 'bob', "interleaved whoami round {$round}");
}
$started = microtime(true);
$waited = $text($alice->callTool('wait_then_whoami', ['ms' => 200]));
$elapsed = microtime(true) - $started;
$check($waited === 'alice' && $elapsed >= 0.2, sprintf('tools/call wait_then_whoami (delay() in the tool) = %s after %.0f ms', $waited, $elapsed * 1000));
$alice->disconnect();
$bob->disconnect();

// Two tools that wait 300 ms each, sent together: on one PAM process they overlap.
$open = static function (string $user) use ($base, $http): string {
    $factory = new Factory();
    $post = static fn (array $message, array $headers = []): ResponseInterface => $http->sendRequest(array_reduce(
        array_keys($headers),
        static fn (RequestInterface $request, string $name): RequestInterface => $request->withHeader($name, $headers[$name]),
        $factory->createRequest('POST', $base . '/mcp')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json, text/event-stream')
            ->withHeader('Authorization', "Bearer token-{$user}")
            ->withBody($factory->createStream(json_encode($message, JSON_THROW_ON_ERROR))),
    ));
    $session = $post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
        'protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'e2e', 'version' => '1.0.0'],
    ]])->getHeaderLine('mcp-session-id');
    $post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], ['Mcp-Session-Id' => $session]);
    return $session;
};
$multi = curl_multi_init();
$handles = [];
foreach (['alice', 'bob'] as $user) {
    $handles[$user] = curl_init($base . '/mcp');
    curl_setopt_array($handles[$user], [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json, text/event-stream', "Authorization: Bearer token-{$user}", 'Mcp-Session-Id: ' . $open($user)],
        CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'wait_then_whoami', 'arguments' => ['ms' => 300]]], JSON_THROW_ON_ERROR),
    ]);
    curl_multi_add_handle($multi, $handles[$user]);
}
$started = microtime(true);
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi, 0.05);
} while ($running > 0);
$elapsed = microtime(true) - $started;
foreach ($handles as $user => $handle) {
    $check(str_contains((string) curl_multi_getcontent($handle), '"text":"' . $user . '"'), "concurrent wait_then_whoami answers {$user}");
}
$check($elapsed < 0.55, sprintf('two 300 ms waits overlap: %.0f ms', $elapsed * 1000));

$builds = [];
for ($i = 0; $i < 8; ++$i) {
    $builds[] = json_decode((string) $http->sendRequest((new Factory())->createRequest('GET', $base . '/builds'))->getBody(), true)['builds'] ?? -1;
}
$check(max($builds) === 1 && min($builds) >= 0, 'SDK server built at most once per worker: ' . implode(',', $builds));

exit($failures === 0 ? 0 : 1);
