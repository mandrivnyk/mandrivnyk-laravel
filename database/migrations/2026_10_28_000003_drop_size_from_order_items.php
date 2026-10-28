<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-540: `order_items.size` (P-518) had its source taken away by P-538 - the client's choice is
 * `catalogue_product_variant_id`. The column is dropped only when it is empty, and the migration
 * proves that itself instead of leaning on a count taken on some earlier day. `size` is a text
 * column, so "filled" is `!= ''` - never `!= 0`, which MySQL reads with the text turned into zero.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('order_items', 'size')) {
            return;
        }

        $filled = DB::table('order_items')->whereNotNull('size')->where('size', '!=', '')->count();
        if ($filled > 0) {
            throw new RuntimeException("P-540: order_items.size is filled in {$filled} row(s); the column is not dropped. Decide what those sizes mean (move them to the variant or the booking) before dropping it - nothing is lost silently.");
        }

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('size');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_items', 'size')) {
            return;
        }

        Schema::table('order_items', function (Blueprint $table): void {
            $table->string('size', 100)->nullable()->after('catalogue_product_variant_id');
        });
    }
};
