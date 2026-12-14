<?php

declare(strict_types=1);

namespace Nimbus\Tests\Fixtures\PublishedMigrations;

use Arcano\Migrations\Migration;

/** An unrelated package migration (published as `add_gadgets`: the first name of the three). */
final class CreateGadgetsMigration extends Migration
{
    public function up(): void
    {
        $this->table('gadgets')
            ->addColumn('id', 'primary', ['nullable' => false])
            ->setPrimaryKeys(['id'])
            ->create();
    }

    public function down(): void
    {
        $this->table('gadgets')->drop();
    }
}
