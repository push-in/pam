<?php

declare(strict_types=1);

namespace Nimbus\Mail;

use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\DateHeader;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Header\IdentificationHeader;
use Symfony\Component\Mime\Header\MailboxHeader;
use Symfony\Component\Mime\Header\MailboxListHeader;
use Symfony\Component\Mime\Header\ParameterizedHeader;
use Symfony\Component\Mime\Header\PathHeader;
use Symfony\Component\Mime\Header\UnstructuredHeader;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\Part\DataPart;

/**
 * Turns a Symfony `Email` into a JSON-safe array and back, for queued mail: every header with
 * its type, the text and HTML bodies with their charsets and each attachment's bytes, name,
 * content type, disposition, content ID and transfer encoding. Never uses `serialize()`.
 *
 * @internal
 */
final class EmailPayload
{
    private function __construct()
    {
    }

    /**
     * @return array<string, mixed>
     * @throws \InvalidArgumentException When the message has a part this format cannot carry.
     */
    public static function encode(Email $email): array
    {
        if ($email::class !== Email::class) {
            throw new \InvalidArgumentException('Only a ' . Email::class . ' can be queued, not a ' . $email::class . '.');
        }
        if ((new \ReflectionMethod(Message::class, 'getBody'))->invoke($email) !== null) {
            throw new \InvalidArgumentException('A queued mail cannot have a body set with setBody(): use text(), html() and attach().');
        }
        if ($email->getTextBody() === null && $email->getHtmlBody() === null && $email->getAttachments() === []) {
            throw new \InvalidArgumentException('A queued mail needs a text or an HTML part or attachments.');
        }
        if ($email->getTo() === [] && $email->getCc() === [] && $email->getBcc() === []) {
            throw new \InvalidArgumentException('A queued mail needs at least one recipient.');
        }
        $headers = [];
        foreach ($email->getHeaders()->all() as $header) {
            $headers[] = self::encodeHeader($header);
        }
        $attachments = [];
        foreach ($email->getAttachments() as $part) {
            $attachments[] = self::encodeAttachment($part);
        }
        return [
            'headers' => $headers,
            'text' => self::encodeBody($email->getTextBody(), $email->getTextCharset()),
            'html' => self::encodeBody($email->getHtmlBody(), $email->getHtmlCharset()),
            'attachments' => $attachments,
        ];
    }

    /**
     * @param array<mixed> $payload
     * @throws \UnexpectedValueException When the payload was not written by encode().
     */
    public static function decode(array $payload): Email
    {
        if (array_keys($payload) !== ['headers', 'text', 'html', 'attachments']
            || !is_array($payload['headers'])
            || !is_array($payload['attachments'])
        ) {
            throw new \UnexpectedValueException('Queued mail payload is invalid.');
        }
        try {
            $email = new Email();
            foreach ($payload['headers'] as $header) {
                self::decodeHeader($email->getHeaders(), $header);
            }
            $text = self::decodeBody($payload['text']);
            if ($text !== null) {
                $email->text($text[0], $text[1]);
            }
            $html = self::decodeBody($payload['html']);
            if ($html !== null) {
                $email->html($html[0], $html[1]);
            }
            foreach ($payload['attachments'] as $attachment) {
                $email->addPart(self::decodeAttachment($attachment));
            }
        } catch (\UnexpectedValueException $invalid) {
            throw $invalid;
        } catch (\Throwable $invalid) {
            throw new \UnexpectedValueException('Queued mail payload is invalid: ' . $invalid->getMessage(), 0, $invalid);
        }
        return $email;
    }

    /** @return array<string, mixed> */
    private static function encodeHeader(object $header): array
    {
        return match (true) {
            $header instanceof MailboxListHeader => [
                'type' => 'mailboxes',
                'name' => $header->getName(),
                'addresses' => array_map(self::encodeAddress(...), $header->getAddresses()),
            ],
            $header instanceof MailboxHeader => ['type' => 'mailbox', 'name' => $header->getName(), 'address' => self::encodeAddress($header->getAddress())],
            $header instanceof PathHeader => ['type' => 'path', 'name' => $header->getName(), 'address' => $header->getAddress()->getAddress()],
            $header instanceof DateHeader => ['type' => 'date', 'name' => $header->getName(), 'value' => $header->getDateTime()->format(\DATE_ATOM)],
            $header instanceof IdentificationHeader => ['type' => 'id', 'name' => $header->getName(), 'ids' => $header->getIds()],
            $header::class === ParameterizedHeader::class => [
                'type' => 'parameterized',
                'name' => $header->getName(),
                'value' => $header->getValue(),
                'parameters' => $header->getParameters(),
            ],
            $header::class === UnstructuredHeader::class => ['type' => 'text', 'name' => $header->getName(), 'value' => $header->getValue()],
            default => throw new \InvalidArgumentException('A queued mail cannot carry a ' . $header::class . ' header.'),
        };
    }

    private static function decodeHeader(Headers $headers, mixed $header): void
    {
        if (!is_array($header) || !is_string($header['name'] ?? null)) {
            throw new \UnexpectedValueException('Queued mail header is invalid.');
        }
        $name = $header['name'];
        match ($header['type'] ?? null) {
            'mailboxes' => $headers->addMailboxListHeader($name, array_map(self::decodeAddress(...), self::listOf($header['addresses'] ?? null))),
            'mailbox' => $headers->addMailboxHeader($name, self::decodeAddress($header['address'] ?? null)),
            'path' => $headers->addPathHeader($name, new Address(self::string($header['address'] ?? null))),
            'date' => $headers->addDateHeader($name, self::date($header['value'] ?? null)),
            'id' => $headers->addIdHeader($name, array_map(self::string(...), self::listOf($header['ids'] ?? null))),
            'parameterized' => $headers->addParameterizedHeader($name, self::string($header['value'] ?? null), self::parameters($header['parameters'] ?? null)),
            'text' => $headers->addTextHeader($name, self::string($header['value'] ?? null)),
            default => throw new \UnexpectedValueException('Queued mail header type is invalid.'),
        };
    }

    /** @return array{0: string, 1: string} */
    private static function encodeAddress(Address $address): array
    {
        return [$address->getAddress(), $address->getName()];
    }

    private static function decodeAddress(mixed $address): Address
    {
        if (!is_array($address) || !array_is_list($address) || count($address) !== 2) {
            throw new \UnexpectedValueException('Queued mail address is invalid.');
        }
        return new Address(self::string($address[0]), self::string($address[1]));
    }

    /**
     * @param resource|string|null $body
     * @return array<string, string>|null
     */
    private static function encodeBody(mixed $body, ?string $charset): ?array
    {
        if ($body === null) {
            return null;
        }
        if (is_string($body)) {
            $bytes = $body;
        } else {
            if (stream_get_meta_data($body)['seekable']) {
                rewind($body);
            }
            $bytes = stream_get_contents($body);
            if ($bytes === false) {
                throw new \InvalidArgumentException('The queued mail body stream could not be read.');
            }
        }
        return ['charset' => $charset ?? 'utf-8'] + self::encodeBytes($bytes);
    }

    /** @return array{0: string, 1: string}|null */
    private static function decodeBody(mixed $body): ?array
    {
        if ($body === null) {
            return null;
        }
        if (!is_array($body) || !is_string($body['charset'] ?? null)) {
            throw new \UnexpectedValueException('Queued mail body is invalid.');
        }
        return [self::decodeBytes($body), $body['charset']];
    }

    /** @return array<string, mixed> */
    private static function encodeAttachment(DataPart $part): array
    {
        if ($part::class !== DataPart::class || iterator_to_array($part->getHeaders()->all(), false) !== []) {
            throw new \InvalidArgumentException('A queued mail can carry only plain ' . DataPart::class . ' attachments, without extra headers.');
        }
        return [
            'filename' => $part->getFilename(),
            'content_type' => $part->getContentType(),
            'disposition' => $part->getDisposition(),
            'content_id' => $part->hasContentId() ? $part->getContentId() : null,
            'encoding' => $part->getPreparedHeaders()->getHeaderBody('Content-Transfer-Encoding'),
            'base64' => base64_encode($part->getBody()),
        ];
    }

    private static function decodeAttachment(mixed $attachment): DataPart
    {
        if (!is_array($attachment)
            || array_keys($attachment) !== ['filename', 'content_type', 'disposition', 'content_id', 'encoding', 'base64']
            || !in_array($attachment['disposition'], ['attachment', 'inline'], true)
        ) {
            throw new \UnexpectedValueException('Queued mail attachment is invalid.');
        }
        $filename = $attachment['filename'] === null ? null : self::string($attachment['filename']);
        $part = new DataPart(
            self::decodeBytes(['base64' => $attachment['base64']]),
            $filename,
            self::string($attachment['content_type']),
            self::string($attachment['encoding']),
        );
        if ($attachment['disposition'] === 'inline') {
            $part->asInline();
        }
        if ($attachment['content_id'] !== null) {
            $part->setContentId(self::string($attachment['content_id']));
        }
        return $part;
    }

    /** @return array<string, string> */
    private static function encodeBytes(string $bytes): array
    {
        return mb_check_encoding($bytes, 'UTF-8') ? ['utf8' => $bytes] : ['base64' => base64_encode($bytes)];
    }

    /** @param array<mixed> $value */
    private static function decodeBytes(array $value): string
    {
        if (is_string($value['utf8'] ?? null)) {
            return $value['utf8'];
        }
        $bytes = is_string($value['base64'] ?? null) ? base64_decode($value['base64'], true) : false;
        if ($bytes === false) {
            throw new \UnexpectedValueException('Queued mail content is invalid.');
        }
        return $bytes;
    }

    private static function date(mixed $value): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat(\DATE_ATOM, self::string($value));
        if ($date === false) {
            throw new \UnexpectedValueException('Queued mail date header is invalid.');
        }
        return $date;
    }

    /** @return array<string, string> */
    private static function parameters(mixed $parameters): array
    {
        if (!is_array($parameters)) {
            throw new \UnexpectedValueException('Queued mail header parameters are invalid.');
        }
        $valid = [];
        foreach ($parameters as $key => $value) {
            $valid[(string) $key] = self::string($value);
        }
        return $valid;
    }

    /** @return list<mixed> */
    private static function listOf(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new \UnexpectedValueException('Queued mail list is invalid.');
        }
        return $value;
    }

    private static function string(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \UnexpectedValueException('Queued mail field is invalid.');
        }
        return $value;
    }
}
