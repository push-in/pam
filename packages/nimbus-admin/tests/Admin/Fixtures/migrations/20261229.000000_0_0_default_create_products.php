<?php

declare(strict_types=1);

namespace Migration;

use Arcano\Migrations\Migration;

class NimbusAdminTestingCreateProducts extends Migration
{
    protected const DATABASE = 'default';

    public function up(): void
    {
        $this->table('products')
            ->addColumn('id', 'primary', ['nullable' => false, 'defaultValue' => null])
            ->addColumn('name', 'string', ['nullable' => false, 'defaultValue' => null, 'size' => 255])
            ->addColumn('photo', 'string', ['nullable' => true, 'defaultValue' => null, 'size' => 255])
            ->addColumn('manual', 'string', ['nullable' => false, 'defaultValue' => '', 'size' => 255])
            ->addIndex(['name'], ['unique' => true])
            ->setPrimaryKeys(['id'])
            ->create();
    }

    public function down(): void
    {
        $this->table('products')->drop();
    }
}
