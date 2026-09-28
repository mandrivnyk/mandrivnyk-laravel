<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-33 (docs/tasks/P-33-product-video.md).
 *
 * `shop_product.video_url` is filled in **61** rental products (measured
 * 2026-09-27) and has no other source: nothing else in legacy carries these
 * links, so leaving the column out would drop the content silently on the
 * cutover, the exact gap the card exists to close. `video_url` is nullable,
 * `varchar(255)` — the same width and nullability as the legacy column
 * (`shop_product.video_url`), not narrowed or made `NOT NULL`: R-06
 * (docs/migration/10-legacy-audit.md, "Що можна покращити структурно") lists
 * four places where this schema is already stricter than the legacy source
 * it feeds from, and each one is a trap on the next import of a wider
 * subset. `CatalogueImporter` fills it unconditionally on every run, the
 * same idiom as `slug` (`shop_product.url`, P-32's docblock on this same
 * table): always overwritten from legacy, never conditionally preserved.
 *
 * **No `weight` column is added here, or anywhere else.** P-33 measured
 * (2026-09-27) that of the 152 non-empty `shop_prokat.weight` rows, 140
 * carry nothing but a number with a unit — the same number `dimension.weight`
 * already carries as a clean characteristic value (P-31,
 * docs/tasks/P-31-attribute-schema.md). A `weight` column here would be a
 * second source of truth for those 140 rows for the sake of 12 rows of
 * human-written text (tent + footprint add-ons, "M/L" size call-outs, a
 * flashlight's beam distance and IPX rating stuffed into the weight field).
 * Those rows belong in the ETL builder's report to the card's owner for a
 * row-by-row decision, not normalized into a column here (P-33, "Ці 12 — у
 * звіт, не в схему"). Whoever next reads R-06's audit and sees
 * "shop_prokat.weight: прогалина" — this is the recorded decision, not an
 * oversight to fix.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->string('video_url')->nullable()->after('slug');
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->dropColumn('video_url');
        });
    }
};
