<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-368-the-order-throws-away-the-ref-it-receives.md. The checkout already receives the carrier's keys of the
 * city and the branch a visitor picked from the list (legacy kept the pick by key too: `np_city_ref`, `np_warehouse_ref`)
 * and threw them away. Two nullable columns keep them: `delivery_city_ref` and `delivery_branch_ref`, the 36-character
 * uuid of the carrier, as `nova_poshta_cities.ref` and `nova_poshta_branches.ref` hold it.
 *
 * They are filled only when the visitor picked from the list, and empty when the text was typed. No foreign key: the
 * directory is a copy that is reloaded and branches close (P-70), and an order must outlive the row it was picked from.
 * The text columns stay the main thing the manager reads. Nothing is backfilled: no past order has a pick to recover.
 *
 * Self-contained, reads no class of the application (P-98). Each step is guarded so a re-run after a half-applied
 * attempt is harmless (MariaDB DDL is not transactional).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'delivery_city_ref')) {
            Schema::table('orders', fn (Blueprint $table) => $table->string('delivery_city_ref', 36)->nullable()->after('delivery_city'));
        }
        if (! Schema::hasColumn('orders', 'delivery_branch_ref')) {
            Schema::table('orders', fn (Blueprint $table) => $table->string('delivery_branch_ref', 36)->nullable()->after('delivery_branch_name'));
        }
    }

    public function down(): void
    {
        foreach (['delivery_branch_ref', 'delivery_city_ref'] as $column) {
            if (Schema::hasColumn('orders', $column)) {
                Schema::table('orders', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
