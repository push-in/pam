<?php

declare(strict_types=1);

namespace Nimbus\Audit;

/**
 * A manual entry built fluently and written by `log()`:
 * `$audit->activity('billing')->performedOn($invoice)->withProperties(['total' => 10])->log('Invoice sent')`.
 * The causer defaults to the request's authenticated principal.
 */
final class PendingActivity
{
    private ?string $event = null;

    private ?string $subjectType = null;

    private ?string $subjectId = null;

    private ?string $causer = null;

    private bool $causerSet = false;

    /** @var array<string, mixed> */
    private array $properties = [];

    public function __construct(private readonly AuditLog $log, private readonly string $logName = 'default')
    {
    }

    /** The subject: an entity (type and primary key from the Arcano schema) or a type with an id. */
    public function performedOn(object|string $subject, int|string|null $id = null): self
    {
        [$this->subjectType, $this->subjectId] = $this->log->subjectKey($subject, $id);
        return $this;
    }

    /** The causer's identifier (`user:42`); null records no causer. */
    public function causedBy(?string $causer): self
    {
        $this->causer = $causer;
        $this->causerSet = true;
        return $this;
    }

    /** @param array<string, mixed> $properties */
    public function withProperties(array $properties): self
    {
        $this->properties = $properties;
        return $this;
    }

    public function withProperty(string $key, mixed $value): self
    {
        $this->properties[$key] = $value;
        return $this;
    }

    public function event(string $event): self
    {
        $this->event = $event;
        return $this;
    }

    /**
     * Writes the entry and returns its id. The value of every secret-named key of the
     * properties, at any depth, is recorded as `***` (see `AuditLog::maskedProperties()`).
     */
    public function log(string $description): int
    {
        return $this->log->write(
            $this->logName,
            $this->event,
            $description,
            $this->subjectType,
            $this->subjectId,
            AuditLog::maskedProperties($this->properties),
            $this->causerSet ? [$this->causer] : null,
        );
    }
}
