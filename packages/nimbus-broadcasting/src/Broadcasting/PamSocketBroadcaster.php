<?php

declare(strict_types=1);

namespace Nimbus\Broadcasting;

use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Nimbus\Security\Crypt;

/**
 * Broadcasts through PAM's native WebSocket server: a channel is a room, and an event is
 * emitted to the room's sockets (across workers and nodes through the server's Redis
 * Streams or NATS adapter).
 *
 * Private and presence channels are joined in two steps, so that a room is only ever joined
 * by the connection the authorization was issued to:
 * 1. the auth route (`BroadcastManager::routes()`) checks the channel for the principal and
 *    answers `auth`, an expiring HMAC of the socket id and the channel (and of the member
 *    data on a presence channel) under a key derived from APP_KEY;
 * 2. the client sends `broadcasting:subscribe` with `channel`, `auth` (and `channel_data`)
 *    over its own WebSocket connection, and the handler that `listen()` registers joins
 *    that connection to the room once the signature matches its own socket id.
 */
final readonly class PamSocketBroadcaster implements Broadcaster
{
    /** Seconds an `auth` signature stays valid for `broadcasting:subscribe`. */
    public const int SIGNATURE_LIFETIME = 300;

    /** PAM socket ids: `socket-N`, or a resumed session id (`ws_safe_session_id()` in c/src/ws_util.c). */
    private const string SOCKET_ID = '/^[A-Za-z0-9._-]{1,128}$/D';

    /** Private and presence channel names, with the characters `Channel` accepts. */
    private const string CHANNEL = '/^(?:private|presence)-[A-Za-z0-9_\-=@,.;]{1,191}$/D';

    /**
     * @param ?\Closure(string, string, array<array-key, mixed>): void $emit Emits to a room;
     *        defaults to `Pam\WS\Server::to($room)->emit()`.
     * @param ?\Closure(string, string): void $join Joins a socket to a room; defaults to
     *        `Pam\WS\Socket::join()`.
     * @param ?string $key Signing key material (32 bytes or more); defaults to APP_KEY, checked
     *        here when it is set (`Crypt::keyFromEnvironment()`).
     * @param ?\Closure(): int $clock
     */
    public function __construct(
        private ?\Closure $emit = null,
        private ?\Closure $join = null,
        #[\SensitiveParameter] private ?string $key = null,
        private ?\Closure $clock = null,
    ) {
        if (($emit === null || $join === null) && !class_exists(\Pam\WS\Server::class)) {
            throw new \LogicException('PamSocketBroadcaster requires the PAM runtime WebSocket server.');
        }
        if ($key !== null && strlen($key) < 32) {
            throw new \InvalidArgumentException('The broadcasting signing key must be at least 32 bytes.');
        }
        // A set but unusable APP_KEY fails at boot, not at the first private subscription
        // (an API-only app has no cookie codec to refuse it first). Without APP_KEY, public
        // channels still work (an empty `APP_KEY=` reads as none); signing a private one then
        // fails.
        if ($key === null && !in_array(getenv('APP_KEY'), [false, ''], true)) {
            self::environmentKey();
        }
    }

    public function broadcast(array $channels, string $event, array $payload, ?string $exceptSocketId = null): void
    {
        foreach ($channels as $channel) {
            if ($this->emit !== null) {
                ($this->emit)($channel, $event, $payload);
                continue;
            }
            (new \Pam\WS\Server())->to($channel)->emit($event, $payload);
        }
    }

    /**
     * Signs the subscription; the socket joins the room only when its own connection sends
     * the signature back (`listen()`).
     *
     * @return array{auth: string, channel_data?: string}
     */
    public function authorizeSocket(string $channel, string $socketId, ?array $presence = null): array
    {
        if (preg_match(self::SOCKET_ID, $socketId) !== 1 || preg_match(self::CHANNEL, $channel) !== 1) {
            throw new HttpException(422, ProblemCode::ValidationFailed, 'socket_id or channel_name is not valid for a PAM socket.');
        }
        $channelData = $presence === null
            ? null
            : json_encode($presence, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $expires = $this->now() + self::SIGNATURE_LIFETIME;
        $auth = $expires . '.' . $this->signature($socketId, $channel, $expires, $channelData);
        return $channelData === null ? ['auth' => $auth] : ['auth' => $auth, 'channel_data' => $channelData];
    }

    /**
     * Registers `broadcasting:subscribe` and `broadcasting:unsubscribe` on a socket and tells
     * the client its socket id (`broadcasting:connected`, for the auth route's `socket_id`).
     * Call it from the WebSocket server's connection handler.
     */
    public function listen(\Pam\WS\Socket $socket): void
    {
        $socket->on('broadcasting:subscribe', function (mixed $data) use ($socket): void {
            $channel = $this->subscribe($socket->id, $data);
            $socket->emit(
                $channel === null ? 'broadcasting:subscription_error' : 'broadcasting:subscribed',
                ['channel' => $channel ?? (is_array($data) && is_string($data['channel'] ?? null) ? $data['channel'] : null)],
            );
        });
        $socket->on('broadcasting:unsubscribe', static function (mixed $data) use ($socket): void {
            if (is_array($data) && is_string($data['channel'] ?? null) && $data['channel'] !== '') {
                $socket->leave($data['channel']);
            }
        });
        $socket->emit('broadcasting:connected', ['socket_id' => $socket->id]);
    }

    /**
     * Joins the socket to the private or presence channel of a valid `broadcasting:subscribe`
     * message signed for this socket id; returns the channel, or null when the message is
     * refused (bad shape, public channel, wrong socket, expired or forged signature).
     */
    public function subscribe(string $socketId, mixed $data): ?string
    {
        if (!is_array($data)) {
            return null;
        }
        $channel = $data['channel'] ?? null;
        $auth = $data['auth'] ?? null;
        $channelData = $data['channel_data'] ?? null;
        if (!is_string($channel) || !is_string($auth) || ($channelData !== null && !is_string($channelData))) {
            return null;
        }
        if (preg_match(self::SOCKET_ID, $socketId) !== 1 || preg_match(self::CHANNEL, $channel) !== 1) {
            return null;
        }
        if (str_starts_with($channel, 'presence-') !== ($channelData !== null)) {
            return null;
        }
        if (preg_match('/^(\d{1,12})\.([0-9a-f]{64})$/D', $auth, $match) !== 1 || (int) $match[1] < $this->now()) {
            return null;
        }
        try {
            $expected = $this->signature($socketId, $channel, (int) $match[1], $channelData);
        } catch (\JsonException) {
            return null; // channel_data that is not UTF-8 was never signed
        }
        if (!hash_equals($expected, $match[2])) {
            return null;
        }
        if ($this->join !== null) {
            ($this->join)($socketId, $channel);
        } else {
            (new \Pam\WS\Socket($socketId))->join($channel);
        }
        if ($channelData !== null) {
            $member = json_decode($channelData, true);
            $this->broadcast([$channel], 'presence:joined', is_array($member) ? $member : []);
        }
        return $channel;
    }

    /**
     * HMAC-SHA256 over a JSON array, so that no socket id, channel or member data can shift
     * into a neighbouring field (a `:`-joined string could be split differently).
     *
     * @throws \JsonException when the member data is not UTF-8
     */
    private function signature(string $socketId, string $channel, int $expires, ?string $channelData): string
    {
        $key = hash_hmac('sha256', 'nimbus.broadcasting.pam-socket.v1', $this->key ?? self::environmentKey(), true);
        $message = json_encode(
            [$socketId, $channel, $expires, $channelData],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        return hash_hmac('sha256', $message, $key);
    }

    /**
     * APP_KEY's bytes, at least 32 of them also with a `pushinbr/nimbus` older than the one
     * whose `Crypt::keyFromEnvironment()` refuses a shorter key itself (board #928).
     */
    private static function environmentKey(): string
    {
        $key = Crypt::keyFromEnvironment();
        if (strlen($key) < 32) {
            throw new \RuntimeException('APP_KEY must be base64:<32 random bytes>, but it decodes to ' . strlen($key)
                . ' bytes. Generate one with Nimbus\\Security\\Crypt::generateKey().');
        }
        return $key;
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }
}
