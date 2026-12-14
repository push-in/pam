<?php

declare(strict_types=1);

namespace Nimbus\Tests\Fixtures\PublishedMigrations;

use Arcano\Migrations\Migration;

/**
 * A later migration of the same package that alters `widgets`, published as
 * `add_widget_color`: its name sorts before `create_widgets`.
 */
final class AddWidgetColorMigration extends Migration
{
    public function up(): void
    {
        $this->table('widgets')
            ->addColumn('color', 'string', ['nullable' => false, 'size' => 16, 'defaultValue' => 'blue'])
            ->update();
    }

    public function down(): void
    {
        $this->table('widgets')->dropColumn('color')->update();
    }
}
