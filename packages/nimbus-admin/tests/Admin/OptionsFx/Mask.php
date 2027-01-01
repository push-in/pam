<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin\OptionsFx;

use Arcano\Annotated\Annotation\Column;
use Arcano\Annotated\Annotation\Entity;

/** Its name is a column read through a get hook: title() shows the mask, not the column. */
#[Entity(role: 'mask', table: 'masks')]
class Mask
{
    #[Column(type: 'primary')]
    public ?int $id = null;

    #[Column(type: 'string')]
    public string $name = '' {
        get => '***' . substr($this->name, -2);
    }
}
