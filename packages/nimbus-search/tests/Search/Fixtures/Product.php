<?php

declare(strict_types=1);

namespace Nimbus\Tests\Search\Fixtures;

use Nimbus\Search\Searchable;

#[Searchable(index: 'products', fields: ['name', 'description'], filterable: ['status'])]
class Product
{
    public ?int $id = null;

    public string $name = '';

    public string $description = '';

    public string $status = 'active';
}
