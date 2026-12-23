<?php

declare(strict_types=1);

namespace Nimbus\Notifications\Webhook;

use IPLib\Address\IPv4;
use IPLib\Factory;
use IPLib\Range\Type;
use Nimbus\Notifications\Http\CurlHttpClient;
use Nimbus\Notifications\Http\HttpClient;
use Nimbus\Notifications\Http\HttpClients;
use Nimbus\Notifications\Http\HttpRequest;
use Nimbus\Notifications\Http\HttpTransportException;
use Nimbus\Notifications\Http\PamHttpClient;
use Nimbus\Notifications\Notifiable;
use Nimbus\Notifications\Notification;
use Nimbus\Notifications\NotificationChannel;
use Nimbus\Notifications\NotificationDeliveryException;

/**
 * Signed JSON POSTs to the URL routed by the notifiable. Timeouts, 408, 429 and 5xx are
 * retryable (the job queue retries them with `sendLater()`); other 4xx are permanent.
 * The secret never enters the job payload.
 *
 * Deliveries go only to public addresses: the host is resolved once, every address must be
 * public, and the request connects to those addresses. The default transport pins them: inside
 * PAM 2.2.43 and later the runtime client (`PamHttpClient`, which does not block the worker),
 * else `CurlHttpClient` when ext-curl is loaded. Loopback, private, link-local, CGNAT, unspecified,
 * multicast and reserved destinations fail permanently with "Webhook destination is not a
 * public address." Failure messages carry neither the network error nor the HTTP status, so
 * they cannot map an internal network; the cause is in `getPrevious()` and `$status`.
 */
final readonly class WebhookChannel implements NotificationChannel
{
    private const string NOT_PUBLIC = 'Webhook destination is not a public address.';

    /** Headers the HTTP transport derives from the request (lower case). */
    private const array TRANSPORT_HEADERS = [
        'connection' => true,
        'content-length' => true,
        'host' => true,
        'transfer-encoding' => true,
    ];

    private HttpClient $http;
    /** @var \Closure(): int */
    private \Closure $clock;
    /** @var \Closure(string): list<string> */
    private \Closure $resolver;

    /**
     * @param (\Closure(string): string)|null $secretFor Per-URL secret; defaults to `$secret`.
     * @param (\Closure(): int)|null $clock
     * @param bool $allowPrivateNetworks Also deliver to loopback, private and other non-public
     *     addresses, as before 0.8.1. Unsafe when users choose the webhook URL: they can make the
     *     server POST to internal services and cloud metadata endpoints (SSRF).
     * @param (\Closure(string): list<string>)|null $resolver The IP addresses of a host name;
     *     defaults to its DNS A and AAAA records plus the system resolver (`/etc/hosts`).
     */
    public function __construct(
        #[\SensitiveParameter] private string $secret,
        ?HttpClient $http = null,
        private float $timeout = 10.0,
        private ?\Closure $secretFor = null,
        ?\Closure $clock = null,
        private bool $allowPrivateNetworks = false,
        ?\Closure $resolver = null,
    ) {
        if ($secret === '' && $secretFor === null) {
            throw new \InvalidArgumentException('Webhook signing secret is required.');
        }
        $this->http = $http ?? self::transport($allowPrivateNetworks);
        $this->clock = $clock ?? time(...);
        $this->resolver = $resolver ?? self::lookup(...);
    }

    /**
     * The default transport: one that connects to the checked addresses, when there is one. The
     * PAM client does since PAM 2.2.43 (`PamHttpClient::pinsAddresses()`, nimbus 0.8.20); with
     * an older runtime or nimbus, curl does.
     */
    private static function transport(bool $allowPrivateNetworks): HttpClient
    {
        $pamPins = class_exists('Pam\Internal\Runtime', false)
            // @phpstan-ignore function.alreadyNarrowedType (nimbus 0.8.19 and earlier, which ^0.8.14 allows)
            && method_exists(PamHttpClient::class, 'pinsAddresses')
            && PamHttpClient::pinsAddresses();

        return $allowPrivateNetworks || $pamPins || !extension_loaded('curl') ? HttpClients::detect() : new CurlHttpClient();
    }

    public function prepare(Notifiable $notifiable, Notification $notification, string $id): ?array
    {
        $url = $notifiable->routeNotificationFor('webhook', $notification);
        if ($url === null || $url === '' || $url === []) {
            return null;
        }
        if (!is_string($url) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw new \InvalidArgumentException('The webhook route must be an http(s) URL.');
        }
        if (!method_exists($notification, 'toWebhook')) {
            throw Notification::notRenderable('webhook', 'toWebhook');
        }
        $message = $notification->toWebhook($notifiable);
        if (is_array($message)) {
            $data = [];
            foreach ($message as $key => $value) {
                $data[(string) $key] = $value;
            }
            $message = WebhookMessage::make($data);
        }
        if (!$message instanceof WebhookMessage) {
            throw new \UnexpectedValueException($notification::class . '::toWebhook() must return a ' . WebhookMessage::class . ' or an array.');
        }
        $message = $message->toArray();
        return [
            'url' => $url,
            'id' => $id,
            'event' => $message['event'] ?? $notification->type(),
            'created_at' => gmdate('Y-m-d\TH:i:s\Z', ($this->clock)()),
            'data' => $message['data'],
            'headers' => $message['headers'],
        ];
    }

    public function deliver(array $payload): void
    {
        $url = $payload['url'] ?? null;
        $id = $payload['id'] ?? null;
        $event = $payload['event'] ?? null;
        $headers = $payload['headers'] ?? [];
        if (!is_string($url) || !is_string($id) || !is_string($event) || !is_array($headers)) {
            throw NotificationDeliveryException::permanent('Webhook payload is invalid.');
        }
        $body = json_encode([
            'id' => $id,
            'event' => $event,
            'created_at' => $payload['created_at'] ?? null,
            'data' => $payload['data'] ?? [],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        [$target, $addresses] = $this->allowPrivateNetworks ? [$url, []] : $this->destination($url);
        $secret = $this->secretFor === null ? $this->secret : ($this->secretFor)($url);
        $request = [
            'Content-Type' => 'application/json',
            'User-Agent' => 'Nimbus-Webhook/1',
            'Nimbus-Event' => $event,
            'Nimbus-Delivery' => $id,
            WebhookSignature::HEADER => WebhookSignature::sign($secret, $body, ($this->clock)()),
        ];
        // Header names are case-insensitive (RFC 9110 §5.1): an application header that names
        // one of the channel's, or one the transport derives from the request, in any case, is
        // dropped instead of going out next to it.
        $taken = array_fill_keys(array_map(strtolower(...), array_keys($request)), true) + self::TRANSPORT_HEADERS;
        foreach ($headers as $name => $value) {
            if (is_string($name) && is_string($value) && !isset($taken[strtolower($name)])) {
                $request[$name] = $value;
                $taken[strtolower($name)] = true;
            }
        }
        try {
            $response = $this->http->send(new HttpRequest('POST', $target, $request, $body, $this->timeout, resolve: $addresses));
        } catch (HttpTransportException $failure) {
            throw new NotificationDeliveryException('Webhook delivery failed.', true, $failure);
        } catch (\InvalidArgumentException $failure) {
            // The request refused a header (a CR, LF or NUL in the event or in a header value of a
            // queued payload): a retry cannot succeed.
            throw new NotificationDeliveryException('Webhook payload is invalid.', false, $failure);
        }
        if ($response->successful()) {
            return;
        }
        $retryable = $response->status === 408 || $response->status === 429 || $response->status >= 500;
        throw new NotificationDeliveryException('Webhook endpoint rejected the delivery.', $retryable, null, $response->status);
    }

    /**
     * The URL to request, rebuilt from the parts that were checked so the transport cannot read
     * another host in it, and the public addresses to connect to (empty when the host is one).
     *
     * @return array{string, list<string>}
     */
    private function destination(string $url): array
    {
        $parts = parse_url($url);
        if (
            !is_array($parts)
            || !in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || !is_string($parts['host'] ?? null)
            || isset($parts['user'])
            || isset($parts['pass'])
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1
        ) {
            throw NotificationDeliveryException::permanent('Webhook URL is invalid.');
        }
        $host = rtrim($parts['host'], '.');
        $literal = str_starts_with($host, '[') && str_ends_with($host, ']') ? substr($host, 1, -1) : $host;
        $isAddress = filter_var($literal, FILTER_VALIDATE_IP) !== false;
        if ($isAddress) {
            $addresses = [$literal];
        } elseif (preg_match('/^(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)*[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?$/iD', $host) !== 1 || strlen($host) > 253) {
            throw NotificationDeliveryException::permanent('Webhook URL is invalid.');
        } elseif (preg_match('/(?:^|\.)(?:\d+|0x[0-9a-f]*)$/iD', $host) === 1) {
            // Ends in a number: URL parsers read it as an IPv4 address (127.1, 0177.0.0.1, 0x7f.1).
            throw NotificationDeliveryException::permanent(self::NOT_PUBLIC);
        } else {
            $addresses = ($this->resolver)($host);
            if ($addresses === []) {
                throw new NotificationDeliveryException('Webhook delivery failed.');
            }
        }
        foreach ($addresses as $address) {
            if (!self::isPublic($address)) {
                throw NotificationDeliveryException::permanent(self::NOT_PUBLIC);
            }
        }
        $target = "{$parts['scheme']}://{$host}"
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . ($parts['path'] ?? '')
            . (isset($parts['query']) ? '?' . $parts['query'] : '');
        return [$target, $isAddress ? [] : $addresses];
    }

    private static function isPublic(string $address): bool
    {
        $parsed = filter_var($address, FILTER_VALIDATE_IP) === false ? null : Factory::parseAddressString($address);
        if ($parsed === null) {
            return false;
        }
        // NAT64 (RFC 6052): a DNS64 resolver synthesises 64:ff9b::/96 for IPv4-only hosts, and
        // the gateway connects to the embedded IPv4 address, so that address is the destination.
        if (Factory::parseRangeString('64:ff9b::/96')?->contains($parsed) === true) {
            $parsed = IPv4::fromBytes(array_slice($parsed->getBytes(), 12));
        }
        return $parsed?->getRangeType() === Type::T_PUBLIC;
    }

    /**
     * The system resolver's IPv4 addresses (`/etc/hosts`, then DNS), which curl tries first, plus
     * the A and AAAA records of the exact name: the trailing dot keeps the resolver's search
     * domains out, so `hooks` is not answered with the records of `hooks.lan`.
     *
     * @return list<string>
     */
    private static function lookup(string $host): array
    {
        $addresses = @gethostbynamel($host) ?: [];
        $records = function_exists('dns_get_record') ? @dns_get_record($host . '.', DNS_A | DNS_AAAA) : false;
        foreach (is_array($records) ? $records : [] as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($address)) {
                $addresses[] = $address;
            }
        }
        return array_values(array_unique($addresses));
    }
}
