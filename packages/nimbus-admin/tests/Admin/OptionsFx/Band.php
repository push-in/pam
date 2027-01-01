<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin\OptionsFx;

use Arcano\Annotated\Annotation\Column;
use Arcano\Annotated\Annotation\Entity;

/** Its name is a virtual property: title() shows it, but it is no column. */
#[Entity(role: 'band', table: 'bands')]
class Band
{
    #[Column(type: 'primary')]
    public ?int $id = null;

    #[Column(type: 'string')]
    public string $first = '';

    #[Column(type: 'string')]
    public string $email = '';

    public string $name {
        get => $this->first;
    }
}
