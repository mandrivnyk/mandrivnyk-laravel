<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-109 (docs/tasks/P-109-board-tabs.md): the groups of the occupancy board, its tabs. A group is a
 * view of the board and nothing else: it names categories, it does not change what category a
 * product is in. `board_group_categories.catalogue_category_id` is UNIQUE, so a category belongs to
 * at most one group and the tabs divide the board instead of multiplying it. "Все інше" is not a row:
 * it is whatever no group names.
 *
 * Self-contained, reads no application code (P-99). Both tables start empty: nothing is declared for
 * the owner.
 *
 * down(): drops both tables. Declared groups are lost, so down() refuses while any exists and names
 * the number.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('board_groups')) {
            Schema::create('board_groups', function (Blueprint $table) {
                $table->id();
                $table->string('name', 64);
                $table->unsignedSmallInteger('sort')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('board_group_categories')) {
            Schema::create('board_group_categories', function (Blueprint $table) {
                $table->id();
                $table->foreignId('board_group_id')->constrained('board_groups')->cascadeOnDelete();
                $table->foreignId('catalogue_category_id')->unique()->constrained('catalogue_categories')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('board_groups')) {
            $declared = DB::table('board_groups')->count();
            if ($declared > 0) {
                throw new RuntimeException(
                    "P-109: cannot roll back, {$declared} board groups are declared by a person. "
                    .'Dropping the tables would lose them; delete the groups first if that is meant.'
                );
            }
        }

        Schema::dropIfExists('board_group_categories');
        Schema::dropIfExists('board_groups');
    }
};
