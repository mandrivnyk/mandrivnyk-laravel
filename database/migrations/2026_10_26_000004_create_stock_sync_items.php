<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-485: one parsed row of a price list, from the legacy's `shop_stocksync_item`. This is what a preview
 * shows and what an import acts on: the supplier's own fields on the left, what we matched on the right.
 *
 * What differs, and why:
 *
 * - `product_id`, `sku_id`, `used_sku_id` were bare ints with `0` for "nothing matched"; here they are
 *   nullable foreign keys on `catalogue_products` and `catalogue_product_variants`, because `0` is a
 *   product id that does not exist and a NULL is the honest way to say "unmatched". They are
 *   `nullOnDelete`: deleting a product must not take the history of what a supplier once offered.
 * - `sku_id` / `used_sku_id` are named for our catalogue - `catalogue_product_variant_id` and
 *   `used_variant_id` - because "sku" is the legacy's word for a variant and keeping both would mean
 *   remembering which is which.
 * - the three indexes of the legacy are kept: by run, by supplier and match key (the one the matching
 *   reads), and by the matched variant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_sync_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_sync_run_id')->constrained('stock_sync_runs')->cascadeOnDelete();
            $table->foreignId('stock_sync_supplier_id')->constrained('stock_sync_suppliers')->cascadeOnDelete();
            $table->unsignedInteger('row_number')->default(0);
            $table->string('match_key', 64)->default('');

            $table->string('barcode', 64)->default('');
            $table->string('vendor_code', 64)->default('');
            $table->string('name')->default('');
            $table->string('brand', 100)->default('');
            $table->string('color', 100)->default('');
            $table->string('size', 50)->default('');
            $table->decimal('price', 15, 4)->default(0);
            $table->decimal('price_opt', 15, 4)->default(0);
            $table->unsignedInteger('quantity')->default(0);

            $table->foreignId('catalogue_product_id')->nullable()->constrained('catalogue_products')->nullOnDelete();
            $table->foreignId('catalogue_product_variant_id')->nullable()->constrained('catalogue_product_variants')->nullOnDelete();
            $table->foreignId('used_variant_id')->nullable()->constrained('catalogue_product_variants')->nullOnDelete();
            $table->decimal('used_price', 15, 4)->default(0);
            $table->string('status', 16)->default('unmatched');
            $table->string('message')->default('');

            $table->index(['stock_sync_supplier_id', 'match_key'], 'stock_sync_items_supplier_key');
            $table->index('catalogue_product_variant_id', 'stock_sync_items_variant');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_sync_items');
    }
};
