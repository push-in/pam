<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin\Fixtures\Arcano;

use Arcano\Annotated\Annotation\Column;
use Arcano\Annotated\Annotation\Entity;

/** `NOT NULL` columns with and without a default, for the fields a form may leave blank. */
#[Entity(role: 'ticket')]
class Ticket
{
    #[Column(type: 'primary')]
    public ?int $id = null;

    #[Column(type: 'string')]
    public string $name = '';

    /** The column and the property have the same default. */
    #[Column(type: 'integer', default: 0)]
    public int $price = 0;

    /** The property's default is what a new record holds: it wins over the column's. */
    #[Column(type: 'integer', default: 5)]
    public int $quantity = 1;

    /** Untyped: only the column knows the default. */
    #[Column(type: 'integer', default: 50)]
    public mixed $capacity = null;

    #[Column(type: 'enum(low,normal,high)', default: 'normal')]
    public string $priority = 'normal';

    /** No default anywhere: required. */
    #[Column(type: 'integer')]
    public int $stock = 0;
}
