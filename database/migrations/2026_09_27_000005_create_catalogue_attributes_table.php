<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-31-attribute-schema.md, docs/decisions/0022-product-attributes.md.
 *
 * `catalogue_attributes` ← legacy `shop_feature`
 * (`legacy/prokat/wa-apps/shop/lib/config/db.php`). Column types below are
 * read from that DDL, not guessed: `code` unique `varchar(64)`, `status`
 * an `enum('public','hidden','private')` reused as `App\Modules\Rental\Enums\AttributeStatus`
 * (string column, PHP-enum cast — not a DB `ENUM`, per this schema's
 * running convention), `selectable`/`multiple` legacy `int` flags become
 * real booleans (`is_selectable`, `is_multiple`).
 *
 * `value_type` (`App\Modules\Rental\Enums\AttributeValueType`) carries
 * legacy `shop_feature.type` — seven of nine legacy cases; the two `2d.`/
 * `3d.` composite cases are excluded per the card (zero rental links).
 *
 * ADR 0022, "Однойменні характеристики не зливаються": `Материал` (5),
 * `Размер` (5), `Вес` (3) stay as distinct rows with distinct `code`s —
 * this table does not deduplicate by `name`, only `code` is unique, and
 * `name` lives in the translations table, not here.
 *
 * Deviation 6 (task "Що зламано — виправляємо"): legacy `shop_feature.count`
 * (cache) is not carried over, same reasoning as `shop_type.count` in
 * `catalogue_product_types`.
 *
 * Deviation 8: `unit` here is the **canonical** unit for the characteristic
 * — the counterpart to `catalogue_attribute_value_options.unit`, which
 * records the unit each value was actually *entered* in. Legacy has no
 * equivalent column at all: `shop_feature_values_dimension.unit` is the
 * only place a unit is recorded, and within one characteristic it disagrees
 * (`Габаритные размеры.0/.1/.2` mixes `cm`, `m`, `mm` — measured
 * `docs/migration/09-product-features.md` section 6). Adding a canonical
 * unit here is what makes that disagreement visible instead of silently
 * absorbed.
 *
 * `parent_id` is a nullable self-reference (component characteristics of a
 * composite size, e.g. `Габаритные размеры.0/.1/.2` under a shared parent —
 * "для компонентів складених розмірів" in the card's list of things kept
 * from legacy `shop_feature.parent_id`). No `onDelete()` is called, so it
 * defaults to `RESTRICT` — **the card does not decide this explicitly**;
 * this is the conservative reading, matching the default this schema
 * applies everywhere else it is not told otherwise (see the port report's
 * open questions).
 *
 * `component_index` is nullable and unrelated to `parent_id`'s meaning in
 * legacy `shop_feature` (which has no such column) — it distinguishes which
 * of a composite's ordered components (`.0`/`.1`/`.2`) a child row is; the
 * card lists it without saying how it is populated, which is an ETL
 * concern the schema only makes room for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_attributes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('value_type');
            $table->string('unit')->nullable();
            $table->boolean('is_selectable')->default(false);
            $table->boolean('is_multiple')->default(false);
            $table->string('status');
            $table->unsignedInteger('sort')->default(0);
            $table->foreignId('parent_id')->nullable()->constrained('catalogue_attributes');
            $table->unsignedTinyInteger('component_index')->nullable();
            $table->unsignedBigInteger('legacy_id')->nullable();
            $table->timestamps();

            $table->index('legacy_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_attributes');
    }
};
