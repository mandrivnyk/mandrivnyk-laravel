<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-483: `catalogue_product_variants.stock`, the count the legacy shop keeps in `shop_product_skus.count`. Unsigned
 * integer, NULLABLE, and the NULL is data, not a gap: in legacy `count IS NULL` stands on 176 SKUs and those are exactly
 * the 176 used variants (measured 2026-10-26) - "the stock is not kept", because a used piece is one piece and
 * `UsedForSale` counts it from the orders. A number means a NEW variant: "this many declared". Legacy range 0..10 010,
 * 1 165 SKUs with a number (221 above zero, 944 zero) - so unsigned. Never default it to 0: a NULL read as zero would
 * say "sold out" of a thing that is simply not counted.
 *
 * The number is a GATE ("is there an offer"), not a quantity to show: 84 of the 107 positive stocks of new variants on
 * published products are exactly 100, the supplier placeholder the project already refused to carry over from the stock
 * table. What is left to buy is derived (stock minus what the orders already sold), never decremented here, because the
 * next import rewrites this column.
 *
 * No data is moved here: `rental:catalogue:variants:import` fills the column (a migration does not read live code or legacy).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_product_variants', function (Blueprint $table) {
            $table->unsignedInteger('stock')->nullable()->after('is_available');
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_product_variants', function (Blueprint $table) {
            $table->dropColumn('stock');
        });
    }
};
