<?php

declare(strict_types=1);

/*
 * Checks one answer of a route before it is timed: a server that answers fast
 * with the wrong thing is out of the run. The rules are those of the
 * TechEmpower tests for each route, plus /upload (the sha256 of the body sent)
 * and /session (a returning visit of a session opened before).
 *
 *   php check.php <route> <status> <content-type> <body file> [<request body file>]
 *
 * Prints a fingerprint of the answer on stdout (the same on every server for
 * the routes whose answer is fixed) and exits 0, or prints why on stderr and
 * exits 1.
 */

[, $route, $status, $contentType, $bodyFile] = array_pad($argv, 5, '');
$requestBody = isset($argv[5]) ? (string) file_get_contents($argv[5]) : '';
$body = (string) file_get_contents($bodyFile);

function fail(string $why): never
{
    fwrite(STDERR, "check: {$why}\n");
    exit(1);
}

function isWorld(mixed $row): bool
{
    return is_array($row) && array_keys($row) === ['id', 'randomNumber']
        && is_int($row['id']) && $row['id'] >= 1 && $row['id'] <= 10_000
        && is_int($row['randomNumber']) && $row['randomNumber'] >= 1 && $row['randomNumber'] <= 10_000;
}

if ($status !== '200') {
    fail("{$route} answered {$status}: " . substr($body, 0, 200));
}
$path = (string) parse_url($route, PHP_URL_PATH);
$type = strtolower(trim(explode(';', $contentType)[0]));
$expectType = match ($path) {
    '/plaintext' => 'text/plain',
    '/fortunes' => 'text/html',
    default => 'application/json',
};
if ($type !== $expectType) {
    fail("{$route} has content-type '{$contentType}', expected {$expectType}");
}

switch ($path) {
    case '/plaintext':
        $body === 'Hello, World!' || fail("/plaintext body " . var_export(substr($body, 0, 80), true));
        echo hash('sha256', $body), "\n";
        break;
    case '/json':
        json_decode($body, true) === ['message' => 'Hello, World!'] || fail('/json body ' . substr($body, 0, 80));
        echo hash('sha256', $body), "\n";
        break;
    case '/db':
        isWorld(json_decode($body, true)) || fail('/db body ' . substr($body, 0, 80));
        echo "world\n";
        break;
    case '/queries':
        parse_str((string) parse_url($route, PHP_URL_QUERY), $query);
        $expected = min(500, max(1, (int) ($query['n'] ?? 1)));
        $rows = json_decode($body, true);
        (is_array($rows) && array_is_list($rows) && count($rows) === $expected && array_filter($rows, isWorld(...)) === $rows)
            || fail("/queries: expected {$expected} rows, got " . substr($body, 0, 80));
        echo "worlds {$expected}\n";
        break;
    case '/fortunes':
        preg_match_all('#<tr><td>(\d+)</td><td>(.*?)</td></tr>#su', $body, $rows, PREG_SET_ORDER);
        count($rows) === 13 || fail('/fortunes: expected 13 rows, got ' . count($rows));
        $rows[0][1] === '11' && str_starts_with($rows[0][2], '&lt;script&gt;')
            || fail('/fortunes: the first row must be fortune 11, escaped: ' . $rows[0][0]);
        in_array('Additional fortune added at request time.', array_column($rows, 2), true)
            || fail('/fortunes: the fortune added at request time is missing');
        str_contains($body, 'フレームワークのベンチマーク') || fail('/fortunes: the UTF-8 fortune is not intact');
        echo hash('sha256', $body), "\n";
        break;
    case '/session':
        // checked with a session opened before (run.sh): a returning visit
        $visits = json_decode($body, true)['visits'] ?? null;
        (is_int($visits) && $visits >= 2) || fail('/session: expected a returning visit, got ' . substr($body, 0, 80));
        echo "session\n";
        break;
    case '/upload':
        json_decode($body, true) === ['sha256' => hash('sha256', $requestBody)]
            || fail('/upload answered ' . substr($body, 0, 120));
        echo hash('sha256', $body), "\n";
        break;
    default:
        fail("no check for {$route}");
}
