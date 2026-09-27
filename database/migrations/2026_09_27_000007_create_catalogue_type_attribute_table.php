<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-31-attribute-schema.md, docs/decisions/0022-product-attributes.md.
 *
 * `catalogue_type_attribute` ← legacy `shop_type_features`
 * (`legacy/prokat/wa-apps/shop/lib/config/db.php`): many-to-many, one
 * characteristic can serve many types — `Вес` serves 19 of the 40 rental
 * types (ADR 0022). `sort` belongs to the pair, same reasoning as
 * `catalogue_category_product.sort`: the field order on a type's form is
 * that type's own, not a property of the characteristic.
 *
 * Primary key is the pair — "первинний ключ по парі, як у легасі" — no
 * surrogate `id`, mirroring legacy's own composite `PRIMARY (type_id,
 * feature_id)` exactly. This is the one join table in the card that
 * explicitly asks for a composite key rather than the `id()` + unique-pair
 * shape this schema used until then (`catalogue_category_product`,
 * `catalogue_variant_image`); read literally rather than made uniform with
 * its siblings. P-35 then followed this table's lead for
 * `catalogue_category_product`; `catalogue_variant_image` still carries a
 * surrogate `id`.
 *
 * Both FKs cascade on delete. The card does not decide this explicitly for
 * this table; cascade was chosen to match this schema's other *pivot*
 * tables between two owning entities (`catalogue_category_product`,
 * `catalogue_variant_image` — both cascade both sides) rather than the
 * "block" default used for FKs that point at a shared/reference resource
 * like `locations` or `suppliers`. Flagged in the port report as a choice,
 * not a certainty.
 *
 * No `legacy_id` and no `timestamps()`: legacy `shop_type_features` itself
 * has neither an own `id` nor timestamp columns, and the card's column list
 * for this table does not mention one either.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_type_attribute', function (Blueprint $table) {
            $table->foreignId('catalogue_product_type_id')
                ->constrained('catalogue_product_types', 'id', 'catalogue_type_attribute_type_id_foreign')
                ->cascadeOnDelete();
            $table->foreignId('catalogue_attribute_id')
                ->constrained('catalogue_attributes', 'id', 'catalogue_type_attribute_attribute_id_foreign')
                ->cascadeOnDelete();
            $table->unsignedInteger('sort')->default(0);

            $table->primary(
                ['catalogue_product_type_id', 'catalogue_attribute_id'],
                'catalogue_type_attribute_type_id_attribute_id_primary'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_type_attribute');
    }
};
