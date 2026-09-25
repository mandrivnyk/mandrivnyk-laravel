<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-14-product-variants.md, docs/architecture/rental-schema.md
 * "Варіанти товару" / "Запас".
 *
 * Six rows in the legacy: "Власний склад", Terra Incognita, Gorgany, Elan,
 * Travel Extreme, Tramp. `code` is unique per the task card; `legacy_id` is
 * only "nullable" there (unlike `catalogue_product_variants.legacy_id`,
 * which the card marks "nullable, unique"), so no unique constraint here —
 * read literally rather than assumed symmetric.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('legacy_id')->nullable();
            $table->timestamps();

            $table->index('legacy_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suppliers');
    }
};
