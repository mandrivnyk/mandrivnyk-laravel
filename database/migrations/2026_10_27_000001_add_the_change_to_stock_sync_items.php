<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-517: «було -> стало» for the rows an APPLICATION touched. The legacy's `shop_stocksync_item` has no
 * such columns (listed 2026-10-27: it is identical to ours), so this is OUR structural addition, not a
 * port: the table held the supplier's side of a row and nothing about what the catalogue did with it.
 *
 * A pair is filled only for a field that really changed in the database (the count the update returned),
 * so «to IS NOT NULL» reads «this run changed it». A used twin's pair is its PRICE only - its stock is
 * never touched (P-447). The rows an application writes are only the touched ones (a matched row that
 * changed something, or a variant zeroed because the file no longer has it - status `zeroed`, a fifth
 * word that leaves the four of the legacy as they were); the unmatched rows of the file are a number on
 * the run, never rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_sync_items', function (Blueprint $table) {
            $table->integer('stock_from')->nullable();
            $table->integer('stock_to')->nullable();
            $table->decimal('price_from', 15, 4)->nullable();
            $table->decimal('price_to', 15, 4)->nullable();
            $table->decimal('used_price_from', 15, 4)->nullable();
            $table->decimal('used_price_to', 15, 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stock_sync_items', function (Blueprint $table) {
            $table->dropColumn(['stock_from', 'stock_to', 'price_from', 'price_to', 'used_price_from', 'used_price_to']);
        });
    }
};
