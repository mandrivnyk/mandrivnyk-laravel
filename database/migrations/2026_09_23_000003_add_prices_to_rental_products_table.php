<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The catalogue had no price at all: the schema described tariffs, which
 * price a rental, but nothing held what the item itself is worth.
 *
 * That matters because the default deposit is derived from the used-item
 * price, falling back to the new-item price (ADR 0014). In the legacy 179 of
 * 201 rental products carry a used price, from 140 to 12 500 UAH, so for the
 * large majority the deposit is decided by a number the new schema had
 * nowhere to keep. `used_price` is the minimum across the SKUs marked "б/у",
 * which is what shopProkatPurchaseOfferPolicy::usedPriceFromSkus() returns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_products', function (Blueprint $table) {
            $table->decimal('price', 15, 2)->nullable()->after('article');
            $table->decimal('used_price', 15, 2)->nullable()->after('price');
        });
    }

    public function down(): void
    {
        Schema::table('rental_products', function (Blueprint $table) {
            $table->dropColumn(['price', 'used_price']);
        });
    }
};
