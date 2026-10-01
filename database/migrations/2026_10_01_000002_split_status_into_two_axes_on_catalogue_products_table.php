<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-44 (docs/tasks/P-44-two-axes-schema.md, ADR 0024): `catalogue_products.status`
 * (`'enabled'|'disabled'`, fed by `shop_prokat.enabled`) held the rental axis
 * under a name that means "state in general". It becomes two booleans:
 *
 * - `is_rentable`  not null, default true  — "is let out for rent";
 * - `is_published` not null, default false — "shown on the site". Nothing
 *   fills it here: every existing row gets the default, which is a
 *   deliberate emptiness, not a fact about the site (P-45 fills it).
 *
 * ORDER IS THE POINT. A column default applies to *new* rows; it is not a
 * migration of the old value. Adding `is_rentable DEFAULT true` to a table
 * with rows makes every row `true` at once, silently re-enabling rental for
 * the products a human switched off. So up() runs in this order, each step
 * leaving `status` intact until the data is proven moved:
 *
 *   1. add both columns (every existing row momentarily carries the default);
 *   2. overwrite `is_rentable` on EVERY row from `status` — `'enabled'` is
 *      true, anything else (only `'disabled'` exists) is false;
 *   3. verify no row disagrees with its `status`, and throw if one does —
 *      before step 4 destroys the evidence;
 *   4. drop `status`.
 *
 * Steps 1 and 4 are guarded with hasColumn(): MariaDB DDL is not
 * transactional, so a throw at step 3 leaves the table half-way, and the
 * guards make a re-run finish the job instead of dying on "duplicate column".
 *
 * down() restores `status` (varchar(16) not null, as `000013` left it) from
 * `is_rentable`, then drops both booleans. `is_published` is lost on the way
 * back: the old schema has nowhere to keep it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('catalogue_products', 'is_rentable')) {
            Schema::table('catalogue_products', function (Blueprint $table) {
                $table->boolean('is_rentable')->default(true)->after('slug');
                $table->boolean('is_published')->default(false)->after('is_rentable');
            });
        }

        if (Schema::hasColumn('catalogue_products', 'status')) {
            DB::table('catalogue_products')->update([
                'is_rentable' => DB::raw("CASE WHEN status = 'enabled' THEN 1 ELSE 0 END"),
            ]);

            $disagreeing = DB::table('catalogue_products')
                ->whereRaw("(status = 'enabled') <> (is_rentable = 1)")
                ->count();
            if ($disagreeing > 0) {
                throw new RuntimeException("P-44: {$disagreeing} catalogue_products rows disagree with their status; status kept.");
            }

            Schema::table('catalogue_products', function (Blueprint $table) {
                $table->dropColumn('status');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('catalogue_products', 'status')) {
            Schema::table('catalogue_products', function (Blueprint $table) {
                $table->string('status', 16)->default('')->after('slug');
            });
        }

        DB::table('catalogue_products')->update([
            'status' => DB::raw("CASE WHEN is_rentable = 1 THEN 'enabled' ELSE 'disabled' END"),
        ]);

        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->string('status', 16)->change();
        });

        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->dropColumn(['is_rentable', 'is_published']);
        });
    }
};
