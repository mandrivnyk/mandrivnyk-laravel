<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-92-product-tags-keywords.md.
 *
 * `catalogue_tags` ← legacy `shop_tag` (`shop_tag(id, name, count)` with a
 * `UNIQUE (name)`; `shop_product_tags(product_id, tag_id)`). A tag is its own
 * entity, not a comma-separated string on the product, so the Ukrainian name
 * (90 `mylang` rows, `type=tag`) has somewhere to live.
 *
 * Structure fixed, content untouched (CLAUDE.md, "Межа покращення"):
 * - legacy `count` is a cache counter and is not carried over (the number of
 *   products is `catalogue_product_tag` rows, counted on read);
 * - the name moves to `catalogue_tag_translations`, as for every other entity;
 * - no unique on the name: legacy's `UNIQUE (name)` runs under an
 *   accent- and case-insensitive collation, so what counts as "the same tag"
 *   there is a collation accident, not a decision. Duplicates are counted by
 *   the reconciliation and left to the owner; nothing here normalises them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_tags', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_tags');
    }
};
