<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin\Fixtures\Arcano;

use Arcano\Annotated\Annotation\Column;
use Arcano\Annotated\Annotation\Entity;

/** A record with an optional picture and a manual that is never null (empty when there is none). */
#[Entity(role: 'product')]
class Product
{
    #[Column(type: 'primary')]
    public ?int $id = null;

    /** Unique: a second product with the same name fails in the database, after the files are written. */
    #[Column(type: 'string')]
    public string $name = '';

    #[Column(type: 'string', nullable: true)]
    public ?string $photo = null;

    #[Column(type: 'string', default: '')]
    public string $manual = '';
}
