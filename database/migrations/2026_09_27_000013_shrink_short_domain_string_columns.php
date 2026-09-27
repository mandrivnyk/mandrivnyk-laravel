<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-35-schema-tidy.md, item 1;
 * docs/migration/10-legacy-audit.md, "Що можна покращити структурно":
 * "`varchar(255)` за замовчуванням там, де домен маленький:
 * `catalogue_products.status`, `rental_tariffs.currency` (3 знаки),
 * `locations.role`, `catalogue_images.source`". The report is explicit
 * this is documentation-by-type, not a move to a DB `ENUM` — none of
 * these four columns gets an `ENUM` here (see
 * `2026_09_22_000004_create_rental_products_table.php`'s own docblock on
 * why `status` stays a plain string, and P-35's card, which repeats the
 * same instruction for all four).
 *
 * Widths, chosen from what each column actually holds today (confirmed
 * against the dev database before writing this migration) plus the PHP
 * enum already casting the column where one exists, not invented:
 *
 * - `rental_tariffs.currency` -> `varchar(3)`, no headroom: every value
 *   is `UAH` and every ISO 4217 code is exactly three letters — the task
 *   card names this width literally ("3 знаки").
 * - `locations.role` -> `varchar(16)`: `App\Modules\Rental\Enums\LocationRole`
 *   defines exactly `customer` (8) and `storage` (7); only `customer` is
 *   in use today (the dev database has one location). 16 leaves room for
 *   a third case without another migration, matching the width legacy
 *   itself uses for comparable short codes (`shop_expense.type`,
 *   `shop_feature_values_range.type` — both `varchar(16)`,
 *   `legacy/prokat/wa-apps/shop/lib/config/db.php`).
 * - `catalogue_products.status` -> `varchar(16)`: `CatalogueImporter`
 *   writes only `enabled` (7) or `disabled` (8) (`app/Modules/Rental/Etl/CatalogueImporter.php`).
 *   Not cast to a PHP enum — the column's own migration docblock already
 *   explains why (document names the column, not its values); this
 *   migration only narrows the width, it does not add a cast.
 * - `catalogue_images.source` -> `varchar(16)`: `CatalogueImage::SOURCE_ORIGINAL`
 *   (`original`, 8) and `SOURCE_DERIVATIVE` (`derivative`, 10) are the
 *   only two values written (`ImageReconciler`); confirmed against the
 *   dev database, which has both.
 *
 * All four are `ALTER TABLE ... MODIFY COLUMN`, narrowing in place — row
 * counts and values are unchanged, only the declared width. `down()`
 * widens back to the framework default (`varchar(255)`), matching each
 * column's original nullability exactly (`currency`/`role`/`status` stay
 * `NOT NULL`; `source` keeps its `default('original')` from
 * `2026_09_25_000010_add_source_to_catalogue_images_table`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->string('status', 16)->change();
        });

        Schema::table('rental_tariffs', function (Blueprint $table) {
            $table->string('currency', 3)->change();
        });

        Schema::table('locations', function (Blueprint $table) {
            $table->string('role', 16)->change();
        });

        Schema::table('catalogue_images', function (Blueprint $table) {
            $table->string('source', 16)->default('original')->change();
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->string('status')->change();
        });

        Schema::table('rental_tariffs', function (Blueprint $table) {
            $table->string('currency')->change();
        });

        Schema::table('locations', function (Blueprint $table) {
            $table->string('role')->change();
        });

        Schema::table('catalogue_images', function (Blueprint $table) {
            $table->string('source')->default('original')->change();
        });
    }
};
