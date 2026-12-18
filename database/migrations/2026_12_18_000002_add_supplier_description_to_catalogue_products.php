<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-687: the supplier's OWN description of a thing, kept as a reference beside the draft that
 * was made from its price-list row - so that whoever writes our description has the source in front of him.
 *
 * It is NOT a public field. The translations' `description` is what the storefront prints; a competitor's
 * words copied there would be published as ours. This column is shown in the admin form only, read-only,
 * and no storefront view reads it. It is not a general «notes» column either: it holds one thing, the raw
 * text the supplier's source gave (Tramp's `<description>`, Ukrainian), and nothing writes anything else
 * into it.
 *
 * The card said «no migration»; the schema had no place for the text (18 columns on this table, none a
 * note; every field of the translations is public) - the owner chose a column on the product (18.12).
 * Nullable with no default: a product that did not come from a supplier row has none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_products', function (Blueprint $table) {
            if (! Schema::hasColumn('catalogue_products', 'supplier_description')) {
                $table->text('supplier_description')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_products', function (Blueprint $table) {
            if (Schema::hasColumn('catalogue_products', 'supplier_description')) {
                $table->dropColumn('supplier_description');
            }
        });
    }
};
