<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin\OptionsFx;

use Arcano\Annotated\Annotation\Column;
use Arcano\Annotated\Annotation\Entity;

/** Its name is a private column: title() cannot read it and shows the title. */
#[Entity(role: 'hive', table: 'hives')]
class Hive
{
    #[Column(type: 'primary')]
    public ?int $id = null;

    #[Column(type: 'string')]
    private string $name = '';

    #[Column(type: 'string')]
    public string $title = '';
}
