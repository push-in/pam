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
$check($names === ['count_calls', 'product_price', 'whoami'], 'tools/list: ' . implode(', ', $names));
$check($text($alice->callTool('product_price', ['sku' => 'sku-1'])) === '1990', 'tools/call product_price = 1990');
$resource = $bob->readResource('catalog://currency')->contents[0] ?? null;
$check(isset($resource->text) && json_decode($resource->text, true) === ['currency' => 'BRL'], 'resources/read catalog://currency');
for ($round = 0; $round < 5; ++$round) {
    $check($text($alice->callTool('whoami')) === 'alice' && $text($bob->callTool('whoami')) === 'bob', "interleaved whoami round {$round}");
}
$alice->disconnect();
$bob->disconnect();

$builds = [];
for ($i = 0; $i < 8; ++$i) {
    $builds[] = json_decode((string) $http->sendRequest((new Factory())->createRequest('GET', $base . '/builds'))->getBody(), true)['builds'] ?? -1;
}
$check(max($builds) === 1 && min($builds) >= 0, 'SDK server built at most once per worker: ' . implode(',', $builds));

exit($failures === 0 ? 0 : 1);
