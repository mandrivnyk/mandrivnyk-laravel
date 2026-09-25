<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-16-product-images.md, docs/architecture/rental-schema.md
 * "Зображення товарів і варіантів".
 *
 * The variant's own subset of its product's gallery, with its own display
 * order (`sort` belongs to the pair, same reasoning as
 * `catalogue_category_product.sort` and `catalogue_variant_stocks`'s
 * composite key — the pairing carries data the two sides alone do not).
 *
 * Named `catalogue_variant_image`, matching the document's own literal
 * table name — **not** alphabetical ("image" < "variant") like every other
 * pivot in this schema (`catalogue_category_product`, and CLAUDE.md's
 * naming rule generally). The document is authoritative over the general
 * convention here; flagged in the port report rather than silently
 * "corrected" to `catalogue_image_variant`.
 *
 * Both FKs cascade on delete: a variant cannot outlive orphaned pivot rows
 * pointing at it, and neither can an image — deleting a product cascades to
 * its `catalogue_images` rows (see that migration), which must in turn take
 * any variant's selection of them with it rather than stranding a pivot row
 * pointing at a deleted image.
 *
 * An image with no pivot row at all is the product's plain gallery; a
 * variant with no pivot rows shows that same gallery rather than nothing —
 * that fallback is `CatalogueProductVariant::galleryImages()`, not
 * anything expressed in this schema.
 *
 * The unique pair and the `(variant, sort)` index get explicit shortened
 * names: the default composite-unique name is 78 characters against
 * MariaDB's 64-char identifier limit, confirmed empirically while writing
 * this migration — the same trim several sibling P-14 migrations applied.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_variant_image', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_product_variant_id')
                ->constrained('catalogue_product_variants')
                ->cascadeOnDelete();
            $table->foreignId('catalogue_image_id')
                ->constrained('catalogue_images')
                ->cascadeOnDelete();
            $table->unsignedInteger('sort')->default(0);

            $table->unique(
                ['catalogue_product_variant_id', 'catalogue_image_id'],
                'catalogue_variant_image_variant_id_image_id_unique'
            );
            $table->index(
                ['catalogue_product_variant_id', 'sort'],
                'catalogue_variant_image_variant_id_sort_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_variant_image');
    }
};
