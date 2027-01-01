<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin\OptionsFx;

use Arcano\Annotated\Annotation\Column;
use Arcano\Annotated\Annotation\Entity;

/** Its name comes from __isset()/__get(): title() shows it, but it is no column. */
#[Entity(role: 'lodge', table: 'lodges')]
class Lodge
{
    #[Column(type: 'primary')]
    public ?int $id = null;

    #[Column(type: 'string')]
    public string $email = '';

    public function __isset(string $name): bool
    {
        return $name === 'name';
    }

    /** @return string|null */
    public function __get(string $name)
    {
        return $name === 'name' ? 'Lodge ' . $this->id : null;
    }
}
