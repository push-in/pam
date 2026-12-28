<?php

declare(strict_types=1);

namespace Migration;

use Arcano\Migrations\Migration;

class NimbusAdminTestingCreateShipments extends Migration
{
    protected const DATABASE = 'default';

    public function up(): void
    {
        $this->table('shipments')
            ->addColumn('id', 'primary', ['nullable' => false, 'defaultValue' => null])
            ->addColumn('code', 'string', ['nullable' => false, 'defaultValue' => null, 'size' => 64])
            ->addColumn('team_id', 'integer', ['nullable' => true, 'defaultValue' => null])
            ->addColumn('note', 'string', ['nullable' => false, 'defaultValue' => '', 'size' => 255])
            ->addIndex(['code'], ['unique' => true])
            ->addForeignKey(['team_id'], 'teams', ['id'])
            ->setPrimaryKeys(['id'])
            ->create();
    }

    public function down(): void
    {
        $this->table('shipments')->drop();
    }
}
