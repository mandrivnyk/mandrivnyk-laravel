<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-31-attribute-schema.md, docs/decisions/0022-product-attributes.md.
 *
 * Deviation 2 ("Що зламано — виправляємо"), the central structural fix of
 * this card: legacy spreads values across **seven** tables
 * (`shop_feature_values_varchar`/`_color`/`_dimension`/`_double`/`_range`/
 * `_text`, plus boolean encoded inline — see below), and
 * `shop_product_features.feature_value_id` points into whichever one
 * `shop_feature.type` says to look in — a join target SQL cannot express
 * and a foreign key cannot enforce. One dictionary table replaces all
 * seven; `catalogue_attribute_values.catalogue_attribute_value_option_id`
 * is a single real FK.
 *
 * Deviation 3: legacy's `boolean` type (278 rental links) never used a
 * values table at all — `feature_value_id` holds a literal `0` or `1`.
 * That is not representable here even if wanted (the column is a genuine
 * FK), which is the point: a `boolean` characteristic gets two ordinary
 * dictionary rows ("Так" / "Ні"), populated by the ETL card that follows
 * this one, not by this migration (no data is seeded here — "жодних
 * даних" is a hard boundary of P-31). The structural guarantee this
 * migration provides is that **no** row in `catalogue_attribute_values`
 * can point anywhere but a real dictionary row, for every `value_type`
 * including `boolean` — there is no longer an id-shaped back door.
 *
 * Deviation 7: legacy's `shop_feature_values_dimension.type` (`varchar(16)`,
 * duplicating `shop_feature.type` on every row) is not carried over — the
 * value's type is already known from `catalogue_attributes.value_type` via
 * the FK.
 *
 * Deviation 8: `unit` here is the unit **as entered** for this specific
 * value (mirrors legacy `shop_feature_values_dimension.unit`, kept
 * per-value because different values of the same characteristic are
 * legitimately entered in different units — 51 rows each of `cm`/`m`/`mm`
 * for `Габаритные размеры.0/.1/.2`, `docs/migration/09-product-features.md`
 * section 6). It sits beside `catalogue_attributes.unit` (canonical),
 * added in that table's migration — together they make a unit mismatch
 * visible rather than silently mixed, which the legacy schema could not
 * do at all.
 *
 * `value` — `string(255)`, matching legacy `shop_feature_values_varchar`/
 * `_color`/`_double`'s own `varchar(255) NOT NULL` width
 * (`legacy/prokat/wa-apps/shop/lib/config/db.php`). `value_numeric` —
 * `double`, nullable, matching legacy `value`/`value_base_unit`'s own
 * `double` type in `shop_feature_values_dimension` (that table is 504/504
 * populated, per ADR 0022) — the base-unit-normalised number for
 * comparison and sorting, kept separate from the display `value` per the
 * card's "Числа окремо від тексту". `color_code` —
 * `unsignedMediumInteger`, matching legacy `shop_feature_values_color.code`
 * (`mediumint(8) unsigned`) exactly.
 *
 * `UNIQUE (catalogue_attribute_id, value)` mirrors legacy's own
 * `UNIQUE (feature_id, value)` on every one of its values tables — this is
 * the constraint ADR 0022 calls out as the structural proof that
 * same-named characteristics (`Материал` × 5, etc.) must **not** be merged:
 * it is what keeps `Cordura` and `сталь` in separate domains.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_attribute_value_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_attribute_id')
                ->constrained('catalogue_attributes', 'id', 'catalogue_attribute_value_options_attribute_id_foreign')
                ->cascadeOnDelete();
            $table->string('value');
            $table->double('value_numeric')->nullable();
            $table->string('unit')->nullable();
            $table->unsignedMediumInteger('color_code')->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->unsignedBigInteger('legacy_id')->nullable();
            $table->timestamps();

            $table->unique(
                ['catalogue_attribute_id', 'value'],
                'catalogue_attribute_value_options_attribute_id_value_unique'
            );
            $table->index('legacy_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_attribute_value_options');
    }
};
