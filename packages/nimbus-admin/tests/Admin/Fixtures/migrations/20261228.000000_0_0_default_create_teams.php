<?php

declare(strict_types=1);

namespace Migration;

use Arcano\Migrations\Migration;

class NimbusAdminTestingCreateTeams extends Migration
{
    protected const DATABASE = 'default';

    public function up(): void
    {
        $this->table('teams')
            ->addColumn('id', 'primary', ['nullable' => false, 'defaultValue' => null])
            ->addColumn('name', 'string', ['nullable' => false, 'defaultValue' => null, 'size' => 255])
            ->addColumn('logo', 'string', ['nullable' => true, 'defaultValue' => null, 'size' => 255])
            ->addColumn('brochure', 'string', ['nullable' => true, 'defaultValue' => null, 'size' => 255])
            ->setPrimaryKeys(['id'])
            ->create();
        $this->table('members')
            ->addColumn('id', 'primary', ['nullable' => false, 'defaultValue' => null])
            ->addColumn('name', 'string', ['nullable' => false, 'defaultValue' => null, 'size' => 255])
            ->addColumn('former_team_id', 'integer', ['nullable' => true, 'defaultValue' => null])
            ->addColumn('team_id', 'integer', ['nullable' => false, 'defaultValue' => null])
            ->setPrimaryKeys(['id'])
            ->create();
    }

    public function down(): void
    {
        $this->table('members')->drop();
        $this->table('teams')->drop();
    }
}
