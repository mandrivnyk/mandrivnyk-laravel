<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-16-product-images.md, docs/architecture/rental-schema.md
 * "Зображення товарів і варіантів".
 *
 * A file belongs to the **product**, not to any one variant: legacy almost
 * never recorded a per-variant image (`shop_product_skus.image_id` filled
 * for only 16 of 199 rental SKUs), so a variant borrowing a subset of the
 * product's gallery (`catalogue_variant_image`) is the only shape that
 * fits the data. Uploading a photo "for a variant" therefore never
 * duplicates a file — it adds one row here and one pivot row.
 *
 * `catalogue_product_id` cascades on delete: deleting a product must take
 * its gallery rows (and, transitively, every `catalogue_variant_image` row
 * pointing at one of them, via that pivot's own cascading FK) with it. The
 * card leaves open whether the *files on disk* are removed too and
 * explicitly allows saying no as long as it is said out loud rather than
 * left a silent leak — see `App\Modules\Rental\Models\CatalogueImage`'s
 * docblock for that choice.
 *
 * `width`/`height`/`size` are nullable: legacy has them for most rows but
 * not all, and the card marks all three nullable rather than backfilling a
 * guess. `alt` is deliberately not a column here — the card is explicit
 * ("Колонки `alt` немає, і це рішення"): legacy's equivalent
 * (`shop_product_images.description`) is `NULL` on every single row, and
 * the storefront instead composes `alt` from the product/variant's own
 * bilingual name (see the `<x-catalogue.picture>` component) rather than
 * storing a third copy of that text here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_product_id')->constrained('catalogue_products')->cascadeOnDelete();
            $table->string('path');
            $table->string('original_filename');
            $table->string('ext', 8);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('size')->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->timestamps();

            $table->index(['catalogue_product_id', 'sort'], 'catalogue_images_product_id_sort_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_images');
    }
};
