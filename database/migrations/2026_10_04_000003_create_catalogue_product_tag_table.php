<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-92-product-tags-keywords.md. Composite primary key by the pair,
 * as in legacy `shop_product_tags` and `catalogue_type_attribute` (P-35: one
 * pivot style). The reverse index serves "products of a tag" and the
 * `catalogue_tag_id` foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_product_tag', function (Blueprint $table) {
            $table->foreignId('catalogue_product_id')->constrained('catalogue_products')->cascadeOnDelete();
            $table->foreignId('catalogue_tag_id')->constrained('catalogue_tags')->cascadeOnDelete();

            $table->primary(['catalogue_product_id', 'catalogue_tag_id']);
            $table->index('catalogue_tag_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_product_tag');
    }
};
