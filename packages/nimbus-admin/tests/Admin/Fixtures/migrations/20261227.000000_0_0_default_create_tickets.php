<?php

declare(strict_types=1);

namespace Migration;

use Arcano\Database\Schema\AbstractColumn;
use Arcano\Migrations\Migration;

class NimbusAdminTestingCreateTickets extends Migration
{
    protected const DATABASE = 'default';

    public function up(): void
    {
        $this->table('tickets')
            ->addColumn('id', 'primary', ['nullable' => false, 'defaultValue' => null])
            ->addColumn('name', 'string', ['nullable' => false, 'defaultValue' => null, 'size' => 255])
            ->addColumn('price', 'integer', ['nullable' => false, 'defaultValue' => 0])
            ->addColumn('quantity', 'integer', ['nullable' => false, 'defaultValue' => 5])
            ->addColumn('capacity', 'integer', ['nullable' => false, 'defaultValue' => 50])
            ->addColumn('priority', 'enum', ['nullable' => false, 'defaultValue' => 'normal', 'values' => ['low', 'normal', 'high']])
            ->addColumn('opens_at', 'datetime', ['nullable' => false, 'defaultValue' => AbstractColumn::DATETIME_NOW])
            ->addColumn('opens_on', 'date', ['nullable' => false, 'defaultValue' => AbstractColumn::DATETIME_NOW])
            ->addColumn('opens_time', 'time', ['nullable' => false, 'defaultValue' => AbstractColumn::DATETIME_NOW])
            ->addColumn('stock', 'integer', ['nullable' => false, 'defaultValue' => null])
            ->setPrimaryKeys(['id'])
            ->create();
    }

    public function down(): void
    {
        $this->table('tickets')->drop();
    }
}
