<?php

declare(strict_types=1);

namespace Nimbus\Tests\Fixtures\PublishedMigrations;

use Arcano\Migrations\Migration;

/** A package migration that creates a table (published as `create_widgets`). */
final class CreateWidgetsMigration extends Migration
{
    public function up(): void
    {
        $this->table('widgets')
            ->addColumn('id', 'primary', ['nullable' => false])
            ->setPrimaryKeys(['id'])
            ->create();
    }

    public function down(): void
    {
        $this->table('widgets')->drop();
    }
}
