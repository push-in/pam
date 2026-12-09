<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin\Fixtures\Arcano;

use Arcano\Annotated\Annotation\Column;
use Arcano\Annotated\Annotation\Entity;

/** Date and time columns for the admin form round trips. */
#[Entity(role: 'event')]
class Event
{
    #[Column(type: 'primary')]
    public ?int $id = null;

    #[Column(type: 'string')]
    public string $name = '';

    #[Column(type: 'datetime', name: 'starts_at', nullable: true)]
    public ?\DateTimeImmutable $startsAt = null;

    #[Column(type: 'date', nullable: true)]
    public ?\DateTimeImmutable $day = null;

    #[Column(type: 'time', name: 'opens_at', nullable: true)]
    public ?\DateTimeImmutable $opensAt = null;

    /** A time of day kept as text. */
    #[Column(type: 'time', name: 'closes_at', nullable: true, typecast: 'string')]
    public ?string $closesAt = null;
}
