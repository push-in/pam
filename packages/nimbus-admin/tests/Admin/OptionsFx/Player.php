<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin\OptionsFx;

use Arcano\Annotated\Annotation\Column;
use Arcano\Annotated\Annotation\Entity;
use Arcano\Annotated\Annotation\Relation\BelongsTo;

#[Entity(role: 'player', table: 'players')]
class Player
{
    #[Column(type: 'primary')]
    public ?int $id = null;

    #[Column(type: 'string')]
    public string $name = '';

    #[BelongsTo(target: Club::class, innerKey: 'club_id')]
    public ?Club $club = null;

    #[BelongsTo(target: Crew::class, innerKey: 'crew_id')]
    public ?Crew $crew = null;

    #[BelongsTo(target: Band::class, innerKey: 'band_id')]
    public ?Band $band = null;

    #[BelongsTo(target: Lodge::class, innerKey: 'lodge_id')]
    public ?Lodge $lodge = null;
}
