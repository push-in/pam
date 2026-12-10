<?php

declare(strict_types=1);

// A client's invalid WebSocket messages, through the runtime's dispatch entry:
// the first 10 within 60 s get the error event and a warning, the 11th closes
// the socket with 1008, later ones are dropped, and the window slides.
use Pam\Internal\Runtime;

$log = tempnam(sys_get_temp_dir(), 'pam-ws-log');
ini_set('error_log', $log);

$dispatch = static function (int $kind, string $payload = ''): array {
    return array_map(
        static fn (array $command): string => $command['event'] === 'close'
            ? 'close:' . ($command['data']['code'] ?? 1000) . ':' . $command['data']['reason']
            : $command['event'],
        json_decode(Runtime::dispatchWs($kind, 'socket-a', $payload), true, 512, JSON_THROW_ON_ERROR),
    );
};
$lines = static function () use ($log): array {
    $levels = [];
    foreach (file($log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        // error_log() to a file prefixes each line with the date.
        $entry = json_decode(substr($line, (int) strpos($line, '{')), true, 512, JSON_THROW_ON_ERROR);
        $levels[] = $entry['level'] . ':' . $entry['message'];
    }
    file_put_contents($log, '');
    return array_count_values($levels);
};

(new \Pam\WS\Server())->on('connection', static function (\Pam\WS\Socket $socket): void {
    $socket->on('boom', static fn () => throw new \RuntimeException('handler failed'));
});
$dispatch(1);

$events = [];
foreach (range(1, 10) as $n) {
    $events = array_merge($events, $dispatch(2, '{"event":"nope"}'));
}
$result = ['first10' => array_count_values($events), 'first10Log' => $lines()];
$result['11th'] = $dispatch(2, 'not json');
$result['12th'] = $dispatch(2, '{"event":"nope"}');
$result['afterCloseLog'] = $lines();

// Disconnect forgets the socket; a new one starts from zero, and old errors leave the window.
$dispatch(3);
$dispatch(1);
foreach (range(1, 10) as $n) {
    $dispatch(2, '42');
}
$state = new ReflectionProperty(Runtime::class, 'wsProtocolErrors');
$state->setValue(null, array_map(
    static fn (array $times): array => array_map(static fn (int|float $at): int|float => $at - 61_000_000_000, $times),
    $state->getValue(),
));
$result['afterWindow'] = $dispatch(2, '42');
$result['handler'] = $dispatch(2, '{"event":"boom"}');
$result['handlerLog'] = $lines();
foreach (range(1, 12) as $n) {
    $dispatch(4, base64_encode('x'));
}
$result['binaryLog'] = $lines();
unlink($log);
echo json_encode($result), "\n";
