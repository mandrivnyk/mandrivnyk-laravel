<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-309-collections-and-related-products.md.
 *
 * Legacy `shop_set` (+ `shop_set_products`) and `shop_product_related`.
 * The legacy set id is a string that doubles as the slug (`promo`, `123`), so
 * `legacy_id` is a varchar here, not a number. Names exist in Russian only in
 * the source; the translation table is shaped for both languages, filled for one.
 *
 * `catalogue_product_relations` keeps ONE row per directed pair with the kind in a
 * varchar(16) (`cross` / `up`; no enum, per the code-width convention). The direction
 * is the point: A -> B says nothing about B -> A, and no mirror row is ever written.
 * Entries and relations carry a composite `legacy_id` ("set:product",
 * "product:legacy_type:related"), the legacy key being composite itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_collections', function (Blueprint $table) {
            $table->id();
            $table->string('legacy_id', 64)->nullable()->unique();
            $table->string('slug', 64)->unique();
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('catalogue_collection_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_collection_id')
                ->constrained('catalogue_collections', 'id', 'catalogue_collection_translations_collection_id_foreign')
                ->cascadeOnDelete();
            $table->string('locale', 5);
            $table->string('name');
            $table->timestamps();

            $table->unique(['catalogue_collection_id', 'locale'], 'catalogue_collection_translations_collection_locale_unique');
        });

        Schema::create('catalogue_collection_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_collection_id')
                ->constrained('catalogue_collections', 'id', 'catalogue_collection_products_collection_id_foreign')
                ->cascadeOnDelete();
            $table->foreignId('catalogue_product_id')
                ->constrained('catalogue_products', 'id', 'catalogue_collection_products_product_id_foreign')
                ->cascadeOnDelete();
            $table->unsignedInteger('sort')->default(0);
            $table->string('legacy_id', 96)->nullable()->unique();
            $table->timestamps();

            $table->unique(['catalogue_collection_id', 'catalogue_product_id'], 'catalogue_collection_products_pair_unique');
        });

        Schema::create('catalogue_product_relations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_product_id')
                ->constrained('catalogue_products', 'id', 'catalogue_product_relations_product_id_foreign')
                ->cascadeOnDelete();
            $table->foreignId('related_product_id')
                ->constrained('catalogue_products', 'id', 'catalogue_product_relations_related_id_foreign')
                ->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('legacy_id', 96)->nullable()->unique();
            $table->timestamps();

            $table->unique(['catalogue_product_id', 'kind', 'related_product_id'], 'catalogue_product_relations_directed_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_product_relations');
        Schema::dropIfExists('catalogue_collection_products');
        Schema::dropIfExists('catalogue_collection_translations');
        Schema::dropIfExists('catalogue_collections');
    }
};
