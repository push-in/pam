<?php

declare(strict_types=1);

namespace Nimbus\Tests\Admin\Fixtures\Arcano;

use Arcano\Annotated\Annotation\Column;
use Arcano\Annotated\Annotation\Entity;

/**
 * Rules only the database knows: `code` is unique, `team_id` must point to a team, and `note`
 * is NOT NULL in the table while the entity allows null.
 */
#[Entity(role: 'shipment')]
class Shipment
{
    #[Column(type: 'primary')]
    public ?int $id = null;

    #[Column(type: 'string')]
    public string $code = '';

    #[Column(type: 'integer', name: 'team_id', nullable: true)]
    public ?int $teamId = null;

    #[Column(type: 'string', nullable: true)]
    public ?string $note = '';
}
