<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin\Fixtures\Arcano;

use Arcano\Annotated\Annotation\Column;
use Arcano\Annotated\Annotation\Entity;
use Arcano\Annotated\Annotation\Relation\BelongsTo;

/** Belongs to a team, and maybe to a former one, declared first. */
#[Entity(role: 'member')]
class Member
{
    #[Column(type: 'primary')]
    public ?int $id = null;

    #[Column(type: 'string')]
    public string $name = '';

    #[BelongsTo(target: Team::class, innerKey: 'former_team_id', nullable: true)]
    public ?Team $formerTeam = null;

    #[BelongsTo(target: Team::class, innerKey: 'team_id')]
    public ?Team $team = null;
}
