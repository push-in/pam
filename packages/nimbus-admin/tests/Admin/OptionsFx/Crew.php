<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin\OptionsFx;

use Arcano\Annotated\Annotation\Column;
use Arcano\Annotated\Annotation\Entity;

#[Entity(role: 'crew', table: 'crews')]
class Crew
{
    #[Column(type: 'primary')]
    public ?int $id = null;

    #[Column(type: 'string')]
    public string $name = '';

    #[Column(type: 'string')]
    public string $email = '';
}
