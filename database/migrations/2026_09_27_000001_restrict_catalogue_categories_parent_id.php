<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-27 (docs/tasks/P-27-category-children.md).
 *
 * `catalogue_categories.parent_id` was `ON DELETE SET NULL` since
 * `2026_09_22_000002_create_rental_categories_table` (carried across the
 * P-13 rename onto `catalogue_categories` by
 * `2026_09_24_000004_rename_rental_catalogue_tables_to_catalogue`, which
 * preserved the rule under the constraint's new name,
 * `catalogue_categories_parent_id_foreign`). Deleting a node quietly
 * promoted its children to root — measured on dev 2026-09-27: the largest
 * branch has 19 subcategories, and the tree already has 75 nodes at the
 * root level. `P-24` made the screen warn about this before it happened;
 * this card removes the silent behaviour itself.
 *
 * `SET NULL` -> `RESTRICT`: a node with children no longer deletes at all,
 * the same way a category that is canonical for a product already refuses
 * to delete (`catalogue_products.catalogue_category_id`, untouched by this
 * migration). Reparenting to the grandparent was considered and rejected —
 * see the task card's "Рішення: блокувати" for the reasoning — in favour of
 * blocking, which loses no data and is easy to relax later if it proves too
 * strict.
 *
 * The constraint name does not change
 * (`catalogue_categories_parent_id_foreign`) — only its `ON DELETE` rule
 * does. `down()` restores `SET NULL` exactly as it read before this
 * migration.
 *
 * This migration does not touch any row: no `parent_id` changes as a
 * result of tightening the rule, only future deletes behave differently.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_categories', function (Blueprint $table) {
            $table->dropForeign('catalogue_categories_parent_id_foreign');
            $table->foreign('parent_id', 'catalogue_categories_parent_id_foreign')
                ->references('id')->on('catalogue_categories');
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_categories', function (Blueprint $table) {
            $table->dropForeign('catalogue_categories_parent_id_foreign');
            $table->foreign('parent_id', 'catalogue_categories_parent_id_foreign')
                ->references('id')->on('catalogue_categories')
                ->nullOnDelete();
        });
    }
};
