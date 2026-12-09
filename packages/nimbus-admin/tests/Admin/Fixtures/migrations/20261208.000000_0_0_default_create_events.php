<?php

declare(strict_types=1);

namespace Migration;

use Arcano\Migrations\Migration;

class NimbusAdminTestingCreateEvents extends Migration
{
    protected const DATABASE = 'default';

    public function up(): void
    {
        $this->table('events')
            ->addColumn('id', 'primary', ['nullable' => false, 'defaultValue' => null])
            ->addColumn('name', 'string', ['nullable' => false, 'defaultValue' => null, 'size' => 255])
            ->addColumn('starts_at', 'datetime', ['nullable' => true, 'defaultValue' => null])
            ->addColumn('day', 'date', ['nullable' => true, 'defaultValue' => null])
            ->addColumn('opens_at', 'time', ['nullable' => true, 'defaultValue' => null])
            ->addColumn('closes_at', 'time', ['nullable' => true, 'defaultValue' => null])
            ->setPrimaryKeys(['id'])
            ->create();
    }

    public function down(): void
    {
        $this->table('events')->drop();
    }
}
