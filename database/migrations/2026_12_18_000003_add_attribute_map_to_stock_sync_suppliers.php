<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-686: which of OUR catalogue attributes a supplier's own characteristic name stands for.
 *
 * A profile setting, like `column_map` and `variant_rules` beside it: one JSON object per supplier,
 * `{"<the supplier's param name>": "<catalogue_attributes.code>"}`. The owner fills it in the profile form;
 * what is not in it is skipped. It holds names only - nothing here writes a value into a product.
 *
 * Nullable with no default: a profile that was never mapped has none, and reads as «nothing is mapped».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_sync_suppliers', function (Blueprint $table) {
            if (! Schema::hasColumn('stock_sync_suppliers', 'attribute_map')) {
                $table->json('attribute_map')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('stock_sync_suppliers', function (Blueprint $table) {
            if (Schema::hasColumn('stock_sync_suppliers', 'attribute_map')) {
                $table->dropColumn('attribute_map');
            }
        });
    }
};
