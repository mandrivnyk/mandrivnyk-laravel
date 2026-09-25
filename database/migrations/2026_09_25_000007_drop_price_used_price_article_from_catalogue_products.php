<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-15-derived-prices.md, ADR 0021, docs/architecture/rental-schema.md
 * "Що стає похідним".
 *
 * `catalogue_products.price`, `.used_price` and `.article` stop being their
 * own columns: with variants in the schema (P-14/E-06) they are two facts
 * derived from `catalogue_product_variants` every time they are read —
 * `App\Modules\Rental\Models\CatalogueProduct::price()` /
 * `usedPrice()` / `article()` — never written again. `E-06` measured the
 * snapshot these three columns held had already drifted from that rule in
 * 123 of 201 products (the stored `price` did not equal the minimum among
 * `new`-condition variants), which is what made keeping them as
 * independently-written columns a standing source of disagreement rather
 * than a cache.
 *
 * `deposit_amount` is deliberately untouched: ADR 0014 makes it the
 * product's own decision, not a derived value, and this card does not
 * touch it.
 *
 * `down()` re-creates the three columns exactly as
 * `2026_09_23_000003_add_prices_to_rental_products_table.php` and
 * `2026_09_23_000002_fix_rental_catalogue_column_types.php` left them
 * (nullable `article` varchar(255), nullable `price`/`used_price`
 * decimal(15,2)) but leaves every row's values empty: the source of truth
 * for what they used to hold is `catalogue_product_variants`, and
 * `rental:catalogue:variants:import` is what would have to repopulate a
 * legacy-derived snapshot on this table, not this migration — this only
 * proves the round trip is structurally reversible (see
 * `CatalogueProductPricesMigrationRollbackTest` for the proof kept in the
 * repository, docs/tasks/README.md: "доказ down() у репозиторії").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->dropColumn(['article', 'price', 'used_price']);
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->string('article')->nullable()->after('slug');
            $table->decimal('price', 15, 2)->nullable()->after('article');
            $table->decimal('used_price', 15, 2)->nullable()->after('price');
        });
    }
};
