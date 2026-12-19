<?php

declare(strict_types=1);

namespace Nimbus\Tests\Integrity;

use Psr\Log\AbstractLogger;

/** Keeps every log record, interpolated and with its context, to check what reaches a log. */
final class MemoryLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array<array-key, mixed>}> */
    public array $records = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }

    /** Everything logged, as one string to search. */
    public function dump(): string
    {
        return json_encode($this->records, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
