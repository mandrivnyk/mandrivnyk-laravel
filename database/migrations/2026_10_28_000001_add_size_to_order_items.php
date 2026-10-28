<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-518: a rental line can now carry the SIZE the visitor picked from the park. The choice is not a
 * catalogue variant (that is the grid the card stops trusting), so `catalogue_product_variant_id` cannot hold it.
 * Nullable: a line without a choice, and every line placed before this card, keeps the null it always had.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->string('size', 100)->nullable()->after('catalogue_product_variant_id');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('size');
        });
    }
};
