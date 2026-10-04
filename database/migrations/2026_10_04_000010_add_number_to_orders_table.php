<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/tasks/P-98-order-number.md: the number a client reads in his letter
     * is its own column, not `id` and not `legacy_id`.
     *
     * A migrated order gets the number it had in legacy (`legacy_id`, the same
     * figure as in the letter). An order of ours, if any exists, continues the
     * numbering after the largest number present, never below 2048.
     * `id` and `legacy_id` are not touched.
     *
     * 2048 is a literal on purpose (P-99): the largest `legacy_id` in legacy is
     * 2047 (measured 2026-10-04) and our numbering starts right after it. A
     * migration is a record of what happened, so it must not read live code;
     * `Order::FIRST_OWN_NUMBER` may change for new orders without rewriting it.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('number')->nullable()->after('id');
        });

        DB::table('orders')->whereNotNull('legacy_id')->update(['number' => DB::raw('legacy_id')]);

        $next = max(2048, (int) DB::table('orders')->max('number') + 1);
        foreach (DB::table('orders')->whereNull('number')->orderBy('id')->pluck('id') as $id) {
            DB::table('orders')->where('id', $id)->update(['number' => $next++]);
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('number')->nullable(false)->change();
            $table->unique('number');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['number']);
            $table->dropColumn('number');
        });
    }
};
