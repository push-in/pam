<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin\Fixtures\Arcano;

use Arcano\Annotated\Annotation\Column;
use Arcano\Annotated\Annotation\Entity;
use Arcano\Annotated\Annotation\Relation\HasMany;

/** A parent whose children point back to it through two belongsTo relations. */
#[Entity(role: 'team')]
class Team
{
    #[Column(type: 'primary')]
    public ?int $id = null;

    #[Column(type: 'string')]
    public string $name = '';

    /** @var list<Member> */
    #[HasMany(target: Member::class, outerKey: 'team_id', collection: 'array')]
    public array $members = [];
}
