<?php

declare(strict_types=1);

namespace Nimbus\Tests\Search\Fixtures;

/** An entity without #[Searchable]: never indexed. */
class Note
{
    public ?int $id = null;

    public string $name = '';

    public string $description = '';

    public string $status = 'active';
}
