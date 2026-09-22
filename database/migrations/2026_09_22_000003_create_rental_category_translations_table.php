<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/rental-schema.md, "Каталог": "Категорії мають таку
     * саму таблицю перекладів" as `rental_product_translations`. The
     * document does not name this table explicitly; named by analogy
     * (see the port report).
     */
    public function up(): void
    {
        Schema::create('rental_category_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_category_id')->constrained('rental_categories')->cascadeOnDelete();
            $table->string('locale');
            $table->string('name');
            $table->string('summary')->nullable();
            $table->text('description')->nullable();
            $table->string('seo_title')->nullable();
            $table->string('seo_description')->nullable();
            $table->timestamps();

            $table->unique(['rental_category_id', 'locale']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_category_translations');
    }
};
