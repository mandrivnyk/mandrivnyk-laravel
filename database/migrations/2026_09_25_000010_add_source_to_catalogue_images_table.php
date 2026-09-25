<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/E-08-images-from-derivatives.md: "рядок у catalogue_images
 * позначає, що джерелом була копія, а не оригінал ... без цього через
 * півроку ніхто не знатиме, які зображення варто перезалити."
 *
 * `source` is `varchar` (not an enum column) NOT NULL default `original` —
 * every one of the 706 rows E-07 already wrote is, factually, sourced from
 * a real legacy original, so the default backfills them correctly without a
 * data migration. `App\Modules\Rental\Etl\ImageImporter` (E-08) sets
 * `derivative` explicitly for rows whose file comes from a generated legacy
 * copy instead (`wa-data/public/.../images/<id>/`) because no original
 * survives in `wa-data/protected`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_images', function (Blueprint $table) {
            $table->string('source')->default('original')->after('legacy_id');
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_images', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
