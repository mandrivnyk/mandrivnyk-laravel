<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-597: which pages stand in the strip above the header (P-583) and in the footer's column (P-584) becomes the
 * owner's to set, instead of a list in `config/sites.php`.
 *
 * The eight ids and the two numbers below are written out here and read from nothing: a migration is a record of
 * what happened, and it must do the same thing on a fresh database in a year (P-99). They were the config's own
 * list - the order of the live site's `#topnav`, read on 2026-11-01 - and they are seeded once so that nothing on
 * the storefront moves until the owner moves it himself.
 */
return new class extends Migration
{
    /** The set `config('sites.prokat.info_pages')` held until this migration, in its own order (by `legacy_id`). */
    private const STRIP = [20, 6, 2, 3, 7, 8, 1, 22];

    /**
     * The place in the strip is the page's place in the list of pages - `sort`, which already orders that list, and
     * not a second column. Two rows have to move for today's order to survive the change: measured on dev 2026-11-02,
     * `sort` ran 20(1), 6(3), 2(4), 3(5), 7(6), then 8 AND 22 both at 10 and 1 at 12 - so the tie put 22 before 1,
     * where the strip has 1 before 22. Numbering those three 10, 11, 12 settles it and leaves every other row alone.
     */
    private const SETTLE = [8 => 10, 1 => 11, 22 => 12];

    public function up(): void
    {
        Schema::table('static_pages', function (Blueprint $table) {
            $table->boolean('in_info_strip')->default(false)->after('is_published');
        });

        DB::table('static_pages')->whereIn('legacy_id', self::STRIP)->update(['in_info_strip' => true]);

        foreach (self::SETTLE as $legacyId => $sort) {
            DB::table('static_pages')->where('legacy_id', $legacyId)->update(['sort' => $sort]);
        }
    }

    public function down(): void
    {
        Schema::table('static_pages', function (Blueprint $table) {
            $table->dropColumn('in_info_strip');
        });

        // The three `sort` numbers are NOT put back: they are an order of pages, true with or without this column,
        // and restoring a tie nobody wants would be a change of its own dressed up as an undo.
    }
};
