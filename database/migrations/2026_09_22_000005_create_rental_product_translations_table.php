<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/rental-schema.md, "Каталог".
     * Unique key `(rental_product_id, locale)` as required by the document.
     */
    public function up(): void
    {
        Schema::create('rental_product_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_product_id')->constrained('rental_products')->cascadeOnDelete();
            $table->string('locale');
            $table->string('name');
            $table->string('summary')->nullable();
            $table->text('description')->nullable();
            $table->string('seo_title')->nullable();
            $table->string('seo_description')->nullable();
            $table->timestamps();

            $table->unique(['rental_product_id', 'locale']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_product_translations');
    }
};
