<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-12-product-identifiers.md, ADR 0020.
 *
 * `condition` had no source in the legacy at all: the state lives in the text
 * of a SKU's name there, and the ETL only ever wrote the constant `'new'` to
 * all 201 products. It is also the wrong level — the physical state of a
 * tent belongs to the fleet unit that comes back from a trip, not to the
 * catalogue entry. Removed along with `ProductCondition`; `fleet_units`
 * already has `condition_note` and `status` waiting for it.
 *
 * This card originally added `barcode` here too. ADR 0021 removed that half:
 * the most common legacy pattern is one article across several barcodes
 * (1 and 2 in 10 products, 1 and 4 in 8, 1 and 8 in 7), because an article
 * names the model while a barcode names a particular colour or size. A single
 * column on the product cannot hold that, so the barcode waits for the
 * variant it belongs to rather than taking a temporary seat here.
 *
 * `down()`: the original column (2026_09_22_000004_create_rental_products_table.php)
 * was `NOT NULL` with *no* default — adding that back verbatim would fail in
 * strict mode against any populated table, since MariaDB has nothing to fill
 * existing rows with. `down()` instead gives it the default the ETL always
 * wrote, `'new'`, which lets MariaDB backfill existing rows itself and keeps
 * the rollback a single reversible step rather than a
 * nullable-then-backfill-then-tighten dance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_products', function (Blueprint $table) {
            $table->dropColumn('condition');
        });
    }

    public function down(): void
    {
        Schema::table('rental_products', function (Blueprint $table) {
            $table->string('condition')->default('new')->after('status');
        });
    }
};
