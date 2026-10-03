<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-90 (docs/tasks/P-90-category-fields.md): the list of filters of a
 * category, in order. Legacy keeps it as a comma separated string in
 * `shop_category.filter` (`"120,55,94,..."`, feature ids, order = order on
 * the page, sometimes the pseudo-token `price`). Here it is a real link to
 * `catalogue_attributes`, with the position as `sort`.
 *
 * Composite primary key (category, attribute), like `catalogue_type_attribute`
 * and `catalogue_category_product`: a characteristic is listed once per
 * category. Both foreign keys cascade: the pair means nothing without either
 * side. No `legacy_id` and no timestamps: legacy has no row here, only a
 * string inside the category.
 *
 * The pseudo-token `price` has no attribute behind it and is not stored; none
 * of the 75 rental categories has it (measured 2026-10-04), the store ones do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_category_filter', function (Blueprint $table) {
            $table->foreignId('catalogue_category_id')
                ->constrained('catalogue_categories', 'id', 'catalogue_category_filter_category_id_foreign')
                ->cascadeOnDelete();
            $table->foreignId('catalogue_attribute_id')
                ->constrained('catalogue_attributes', 'id', 'catalogue_category_filter_attribute_id_foreign')
                ->cascadeOnDelete();
            $table->unsignedInteger('sort')->default(0);

            $table->primary(
                ['catalogue_category_id', 'catalogue_attribute_id'],
                'catalogue_category_filter_category_id_attribute_id_primary'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_category_filter');
    }
};
