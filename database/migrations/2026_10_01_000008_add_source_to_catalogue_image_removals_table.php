<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-56 (docs/tasks/P-56-removals-source.md): `catalogue_image_removals.legacy_id`
 * was unique on its own, but P-51 brought category pictures from another legacy
 * table (`shop_wmimageincat_images`) whose ids 1..63 live inside the product-image
 * id range. A trace of category picture 42 would forbid importing product
 * picture 42. The key becomes the pair `(source, legacy_id)`, the pattern of
 * `client_legacy_links`.
 *
 * `source` ends up varchar(16) NOT NULL with NO default: a default of
 * `product` is exactly the collision coming back with the third source, so
 * every writer names the source. A table with rows cannot get a NOT NULL
 * column without a default in one step, so the order (as in P-44) is:
 *
 *   1. add `source` nullable;
 *   2. set `product` explicitly on every row that has none: before this
 *      card every trace was a product-image trace;
 *   3. verify no row is left without a source, throw if one is;
 *   4. make it NOT NULL (no default);
 *   5. add unique (source, legacy_id);
 *   6. drop the old unique on legacy_id (after 5, so there is never a moment
 *      without uniqueness).
 *
 * Steps 1, 5 and 6 are guarded: MariaDB DDL is not transactional, so a throw
 * halfway must be finishable by a re-run.
 *
 * down(): category traces cannot live in the old schema (their id would
 * collide with, or be mistaken for, a product id), so they are deleted; then
 * the old unique returns, the pair unique goes, and the column goes.
 */
return new class extends Migration
{
    private const TABLE = 'catalogue_image_removals';

    private const OLD_UNIQUE = 'catalogue_image_removals_legacy_id_unique';

    private const NEW_UNIQUE = 'catalogue_image_removals_source_legacy_id_unique';

    public function up(): void
    {
        if (! Schema::hasColumn(self::TABLE, 'source')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->string('source', 16)->nullable()->after('id');
            });
        }

        DB::table(self::TABLE)->whereNull('source')->update(['source' => 'product']);

        $empty = DB::table(self::TABLE)->whereNull('source')->count();
        if ($empty > 0) {
            throw new RuntimeException("P-56: {$empty} catalogue_image_removals rows still have no source.");
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->string('source', 16)->nullable(false)->change();
        });

        if (! Schema::hasIndex(self::TABLE, self::NEW_UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique(['source', 'legacy_id'], self::NEW_UNIQUE);
            });
        }

        if (Schema::hasIndex(self::TABLE, self::OLD_UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropUnique(self::OLD_UNIQUE);
            });
        }
    }

    public function down(): void
    {
        DB::table(self::TABLE)->where('source', '!=', 'product')->delete();

        if (! Schema::hasIndex(self::TABLE, self::OLD_UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique('legacy_id', self::OLD_UNIQUE);
            });
        }

        if (Schema::hasIndex(self::TABLE, self::NEW_UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropUnique(self::NEW_UNIQUE);
            });
        }

        if (Schema::hasColumn(self::TABLE, 'source')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropColumn('source');
            });
        }
    }
};
