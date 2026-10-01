<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * P-51 (docs/tasks/P-51-category-image.md): the picture of a catalogue
     * category. Schema only; the import and the admin form are the next card.
     *
     * UNIQUE on `catalogue_category_id`: one picture per category. Legacy has
     * no category with two (measured 2026-10-01), and the three slots of its
     * form ("Баннер", "Изображение", "Иконка") are capabilities of a foreign
     * interface, not our data. No roles (`type_image`) are modelled.
     *
     * A separate table, not `catalogue_images`: there `catalogue_product_id`
     * is NOT NULL with a cascade. Making it nullable and adding
     * `catalogue_category_id` would give a row two mutually exclusive owners
     * with no type field, which is a structural defect.
     *
     * `source` (`original` | `derivative`, plain varchar, no enum): in 10 of
     * the 43 in-scope rows the original is lost and the file is the public
     * 200 px copy, the same case E-08 recorded for products.
     *
     * `legacy_id` is the id of a `shop_wmimageincat_images` row in legacy:
     * unique, no foreign key. `width`, `height`, `size` are nullable.
     */
    public function up(): void
    {
        Schema::create('catalogue_category_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_category_id')->unique()->constrained('catalogue_categories')->cascadeOnDelete();
            $table->string('path', 255);
            $table->string('original_filename', 255);
            $table->string('ext', 8);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('size')->nullable();
            $table->string('source', 16)->default('original');
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_category_images');
    }
};
