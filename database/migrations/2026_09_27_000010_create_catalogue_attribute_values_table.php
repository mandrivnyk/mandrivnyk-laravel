<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-31-attribute-schema.md, docs/decisions/0022-product-attributes.md.
 *
 * `catalogue_attribute_values` ← legacy `shop_product_features`
 * (`legacy/prokat/wa-apps/shop/lib/config/db.php`) — one row per "product ×
 * characteristic × value" fact, "значення, по рядку на пару «товар ×
 * характеристика»" (ADR 0022), with an optional variant.
 *
 * Deviation 1 (task "Що зламано — виправляємо"): every FK below is real —
 * legacy's `shop_product_features` is `MyISAM` with **no** foreign keys at
 * all, so `feature_value_id` "спокійно вкаже на видалене значення". Here
 * `catalogue_attribute_value_option_id` cannot reference a row that does
 * not exist, structurally closing that hole.
 *
 * `catalogue_product_variant_id` is nullable — kept from legacy's own
 * `sku_id IS NOT NULL` shape ("`sku_id` у звʼязку nullable — значення може
 * належати артикулу, а не товару", 159 of 2 834 rental links measured at
 * the variant level, `docs/migration/09-product-features.md` section 1).
 * Cascades on delete along with the other three FKs: none of the four
 * parents this row depends on (product, attribute, value option, variant)
 * can be deleted while leaving this row pointing at nothing — the same
 * "cannot outlive an orphaned row" reasoning applied throughout this schema
 * to `catalogue_variant_translations`, `catalogue_variant_image`, etc.
 *
 * `UNIQUE (catalogue_product_id, catalogue_product_variant_id,
 * catalogue_attribute_id, catalogue_attribute_value_option_id)` is the
 * card's own words — "дзеркало унікального ключа легасі" — mirroring
 * `shop_product_features`'s `UNIQUE (product_id, sku_id, feature_id,
 * feature_value_id)` column-for-column. Multi-valued characteristics
 * (`is_multiple`, 548 links across 173 product×characteristic pairs, up to
 * 13 values on one pair) are simply several rows under this key — the card
 * is explicit the schema does **not** additionally constrain "one row per
 * product+characteristic": "схема на нього не спирається".
 *
 * No `legacy_id`: the card's column list for this table does not include
 * one, unlike every other table in this card. This reads as intentional
 * rather than an oversight — the four-column unique key above already
 * serves as the upsert idempotency key the way `(entity_id, locale)` does
 * for every translations table in this schema, even though
 * `shop_product_features` (unlike `shop_type_features`) does have its own
 * legacy `id`. Flagged in the port report as a discrepancy with
 * CLAUDE.md's blanket "`legacy_id` on every table with legacy data" rule —
 * the task card is followed literally per its own "схема документа —
 * істина" instruction.
 *
 * No `timestamps()`, matching this schema's closest structural analogue,
 * `catalogue_category_product` (a join row carrying a `sort`/pivot-like fact
 * rather than an independently-edited record; P-35 has since given that
 * table a composite key too, so the two now match in shape as well) —
 * not `catalogue_variant_stocks`, which does have timestamps. The card does
 * not decide this either way; flagged in the port report.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_attribute_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_product_id')
                ->constrained('catalogue_products', 'id', 'catalogue_attribute_values_product_id_foreign')
                ->cascadeOnDelete();
            $table->foreignId('catalogue_attribute_id')
                ->constrained('catalogue_attributes', 'id', 'catalogue_attribute_values_attribute_id_foreign')
                ->cascadeOnDelete();
            $table->foreignId('catalogue_attribute_value_option_id')
                ->constrained('catalogue_attribute_value_options', 'id', 'catalogue_attribute_values_option_id_foreign')
                ->cascadeOnDelete();
            $table->foreignId('catalogue_product_variant_id')
                ->nullable()
                ->constrained('catalogue_product_variants', 'id', 'catalogue_attribute_values_variant_id_foreign')
                ->cascadeOnDelete();
            $table->unsignedInteger('sort')->default(0);

            $table->unique(
                ['catalogue_product_id', 'catalogue_product_variant_id', 'catalogue_attribute_id', 'catalogue_attribute_value_option_id'],
                'catalogue_attribute_values_product_variant_attr_option_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_attribute_values');
    }
};
