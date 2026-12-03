<?php

declare(strict_types=1);

namespace Nimbus\Database;

enum EntityChangeType: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';
}
